<?php

require_once __DIR__ . '/BaseApiManager.php';

class UserApi extends BaseApiManager {
    
    public $apiName = 'UserApi';
    
    public function __construct(private AuthService $auth, private UserRepository $users) {
        parent::__construct();
    }

    public function indexAction() {
        $this->response($this->auth->user(), 200);
    }
    
    public function viewAction() {
        $this->indexAction();
    }
    
    public function createAction() {
        $params = $this->requestParameters;
        $action = $this->requestUri[0] ?? '';

        if ($action === 'logout') {
            $this->auth->logout();
            return $this->response(['ok'=>true], 200);
        }
        
        $login = trim((string)($params['login'] ?? ''));
        $password = (string)($params['password'] ?? '');
        
        if ($action === 'register') {
            
            if (!$login || strlen($login) > 100 || strlen($password) < 8 || strlen($password) > 72) {
                throw new InvalidArgumentException(
                    'Логин не должен превышать 100 символов, пароль от 8 до 72'
                );
            }
            
            if ($this->users->findByLogin(mb_strtolower($login))) {
                throw new InvalidArgumentException('Логин занят');
            }
            
            $this->auth->register($login, $password);

        } elseif ($action !== 'login') {
            return $this->response(['error'=>'Неизвестный запрос'], 404);
        }
        
        if (!$this->auth->login($login,$password)) {
            return $this->response(['error'=>'Неверный логин или пароль'], 401);
        }
        $this->response(['ok'=>true], 200);
    }

    public function updateAction() {
        $user = $this->auth->user();

        if (!$user) {
            return $this->response(['error' => 'Войдите в аккаунт'], 401);
        }
        
        $params = $this->requestParameters;
        $old = $this->users->findByLogin($user['login']);
        
        if (!password_verify((string)($params['current'] ?? ''), $old['password_hash'])) {
            throw new InvalidArgumentException('Неверный текущий пароль');
        }
        $password = (string)($params['password'] ?? '');
        
        if (strlen($password) < 8 || strlen($password) > 72) {
            throw new InvalidArgumentException('Пароль должен быть от 8 до 72 символов');
        }
        
        $this->users->updatePasswordHash($user['id'], password_hash($password, PASSWORD_DEFAULT));
        $this->response(['ok' => true], 200);
    }
    public function deleteAction() {
        $user = $this->auth->user();

        if (!$user) {
            return $this->response(['error' => 'Войдите в аккаунт'], 401);
        }
        
        $old = $this->users->findByLogin($user['login']);
        
        if (!password_verify((string)($this->requestParameters['password'] ?? ''), $old['password_hash'])) {
            throw new InvalidArgumentException('Неверный пароль');
        }
        
        $config = require __DIR__.'/../../../config.php';
        
        $db = new DatabaseManager($config['database']);
        $q = $db->getConnection()->prepare(
            'SELECT DISTINCT source_file_path FROM TUG WHERE user_id = ?'
        );
        $q->execute([$user['id']]);
        $folders = $q->fetchAll(PDO::FETCH_COLUMN);
        $this->users->delete($user['id']);
        
        foreach ($folders as $folder) {
            if (!preg_match('/^[a-f0-9]{32}$/D', (string)$folder)) {
                continue;
            }
            
            $path = $config['uploads'].'/'.$folder;
            
            if (!is_dir($path) || is_link($path)) {
                continue;
            }
            
            foreach (glob($path.'/*') as $file) if (is_file($file)) unlink($file);
            rmdir($path);
        }
        $this->auth->logout();
        $this->response(['ok'=>true], 200);
    }
}
