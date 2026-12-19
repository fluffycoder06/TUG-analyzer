<?php

require_once __DIR__.'/BaseApiManager.php';

class TugApi extends BaseApiManager {

    public $apiName = 'TugApi';
    private int $userId;
    
    public function __construct(private AuthService $auth, private TugRepository $tugs, private PDO $db, private array $config) {
        parent::__construct();
    }

    public function run() {
        $user = $this->auth->user();
        if (!$user) {
            return $this->response(['error'=>'Войдите в аккаунт'], 401);
        }
        $this->userId = $user['id'];
        parent::run();
    }

    public function indexAction() {
        $rows = $this->tugs->listForUser($this->userId) ?? [];
        
        foreach ($rows as &$row) {
            $row['archive_key'] = basename($row['source_file_path'] ?? '');
            unset($row['source_file_path']);
        }
        
        $this->response($rows, 200);
    }

    public function viewAction() {
        if (($this->requestUri[0] ?? '') === 'statistics') {
            return $this->response([
                'durations' => $this->tugs->compareDurations($this->userId),
                'longest_phases' => $this->tugs->getLongestPhases($this->userId)
            ], 200);
        }

        $id = (int)($this->requestUri[0] ?? 0);
        $row = $this->tugs->findForUser($id, $this->userId);

        if (!$row) {
            return $this->response(['error'=>'Попытка не найдена'], 404);
        }
        
        $q = $this->db->prepare(
            'SELECT * FROM TUG_Phases WHERE tug_id=? ORDER BY phase_order'
        );
        $q->execute([$id]);
        $phases = $q->fetchAll();
        
        $q = $this->db->prepare(
            'SELECT * FROM TUG_Stats WHERE tug_id=?'
        );
        $q->execute([$id]);
        $stats = $q->fetch();
        
        if (($this->requestUri[1] ?? '') === 'plot') {
            
            $sensor = $this->requestParameters['sensor'] ?? 'accelerometer';
            
            $sensorlist = ['accelerometer', 'gyroscope', 'orientation'];
            if (!$phases || !in_array($sensor, $sensorlist, true)) {
                throw new InvalidArgumentException('Нет данных графика');
            }

            $intervals = array_map(
                fn($p) => [
                    'start_s' => $p['start_secs'],
                    'end_s' => $p['end_secs']
                ],
                $phases
            );
            
            $png = runPython(
                [
                    'plot',
                    $this->config['uploads'].'/'.basename($row['source_file_path']),
                    $sensor
                ],
                json_encode(
                    [
                        'start_s' => $intervals[0]['start_s'],
                        'end_s' => end($intervals)['end_s'],
                        'intervals' => $intervals
                    ]
                )
            );
            
            header('Content-Type: image/png');
            echo $png;
            return;
        }

        unset($row['source_file_path']);
        $this->response(
            [
                'attempt' => $row,
                'phases' => $phases,
                'stats' => $stats
            ],
            200
        );
    }
    
    public function createAction() {
        $file = $_FILES['archive'] ?? null;
        
        if (!$file || $file['error'] !== UPLOAD_ERR_OK || $file['size'] > $this->config['upload_max_mb'] * 1024 * 1024) {
            throw new InvalidArgumentException('Выберите ZIP до '.$this->config['upload_max_mb'].' МБ');
        }

        $extractor = new ArchiveExtractor(
            $this->config['uploads'],
            $this->config['csv_max_mb'] * 1024 * 1024
        );
        
        $paths = $extractor->extract($file['tmp_name']);
        $folder = dirname(reset($paths));
        
        try {
            
            $result = json_decode(
                runPython(['analyze', $folder]),
                true,
                512,
                JSON_THROW_ON_ERROR
            );
            
            $expected = [
                'GET_UP',
                'GO_FORWARD',
                'TURN_AROUND',
                'GO_BACK',
                'TURN_BEFORE_SIT_DOWN',
                'SIT_DOWN'
            ];
            
            foreach ($result['attempts'] as $attempt) {
                if (array_column($attempt['intervals'], 'phase') !== $expected) {
                    throw new InvalidArgumentException(
                        'Python вернул неверную последовательность фаз. Проверьте версию tug_phasing.py'
                    );
                }
            }

            $ids = [];
            foreach ($result['attempts'] as $attempt) {
                
                $id = $this->tugs->createAttempt(
                    $this->userId,
                    basename($file['name']), basename($folder)
                );
                
                $ids[] = $id; $this->tugs->markProcessing($id, $this->userId);
                
                try {
                    
                    $phases = array_map(
                        fn($p) => [
                            'phase_name' => $p['phase'],
                            'start_secs' => $p['start_s'],
                            'end_secs' => $p['end_s']
                        ],
                        $attempt['intervals']
                    );

                    $stats = [];
                    foreach (['linear' => 'accelerometer', 'angular' => 'gyroscope'] as $prefix => $sensor) {
                        foreach ([
                            'mean' => 'mean',
                            'q1' => 'q1',
                            'q2' => 'median',
                            'q3' => 'q3',
                            'std' => 'std',
                            'cv' => 'cv_percent',
                            'peak' =>' peak'
                        ] as $key => $source
                        ) {
                            $stats[$prefix.'_'.$key] = $attempt['stats'][$sensor][$source] ?? null;
                        }
                    }

                    $this->tugs->saveResult($id, $this->userId, $phases, $stats, $attempt['duration_s'], 'tug-v1');
                } catch (Throwable $e) {
                    $this->tugs->markFailed($id, $this->userId, 'Ошибка сохранения');
                    throw $e;
                }
            }
            
            $this->response(['ids' => $ids], 201);
        
        } catch (Throwable $e) {
            if (empty($ids)) {
                foreach (glob($folder.'/*') as $path) {
                    unlink($path);
                }
                rmdir($folder);
            }
            throw $e;
        }
    }
    public function updateAction() {
        $this->response(['error' => 'Не поддерживается'], 400);
    }
    
    public function deleteAction() {

        $archiveKey = $this->requestUri[0] ?? '';

        if (!preg_match('/^[a-f0-9]{32}$/D', $archiveKey)) {
            return $this->response([
                'error' => 'Некорректный идентификатор архива'
            ], 400);
        }

        if (!$this->tugs->deleteArchive($this->userId, $archiveKey)) {
            return $this->response([
                'error' => 'Архив не найден'
            ], 404);
        }

        $folder = $this->config['uploads'] . '/' . $archiveKey;

        $filesDeleted = true;

        $sensors = ['accelerometer.csv', 'gyroscope.csv', 'orientation.csv'];
        foreach ($sensors as $name) {
            $file = $folder . '/' . $name;

            if (is_file($file) && !unlink($file)) {
                $filesDeleted = false;
            }
        }

        if (is_dir($folder) && !rmdir($folder)) {
            $filesDeleted = false;
        }

        $this->response(['ok' => true, 'files_deleted' => $filesDeleted], 200);
    }

}
