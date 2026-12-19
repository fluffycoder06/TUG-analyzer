<?php

class TugRepository {

    private PDO $db;

    public function __construct(PDO $db) {
        $this->db = $db;
    }

    // Import service transmits the filepath here after file saving. SQL sets up uploaded status by default
    public function createAttempt(int $userId, string $fileName, string $filePath): int {
        $query = $this->db->prepare(
            'INSERT INTO TUG (user_id, attempt_no, source_file_name, source_file_path, created_at)
             SELECT :user_id, COALESCE(MAX(attempt_no), 0) + 1, :file_name, :file_path, CURRENT_TIMESTAMP
             FROM TUG
             WHERE user_id = :user_id'
        );
        $query->execute([
            'user_id' => $userId,
            'file_name' => $fileName,
            'file_path' => $filePath 
        ]);

        return (int) $this->db->lastInsertId();
    }

    public function listForUser(int $userId): ?array {
        $query = $this->db->prepare(
            'SELECT * FROM TUG WHERE user_id = :user_id ORDER BY attempt_no'
        );
        $query->execute(['user_id' => $userId]);
        $attempts = $query->fetchAll();

        return $attempts ?: null;
    }

    // Среднее время завершённых попыток пользователя.
    public function compareDurations(int $userId): array {
        $query = $this->db->prepare(
            "SELECT id, attempt_no, total_duration_secs,
                (SELECT AVG(total_duration_secs) FROM TUG
                 WHERE user_id = :user_id AND status = 'completed') AS avg_duration_secs
             FROM TUG WHERE user_id = :user_id AND status = 'completed'
             ORDER BY attempt_no"
        );
        $query->execute(['user_id' => $userId]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    // Самые длительные фазы каждой завершённой попытки (включая равные).
    public function getLongestPhases(int $userId): array {
        $query = $this->db->prepare(
            "SELECT t.id AS tug_id, t.attempt_no, p.phase_name, p.duration_secs
             FROM TUG AS t JOIN TUG_Phases AS p ON p.tug_id = t.id
             WHERE t.user_id = :user_id AND t.status = 'completed'
               AND p.duration_secs = (SELECT MAX(p2.duration_secs) FROM TUG_Phases AS p2
                                      WHERE p2.tug_id = t.id)
             ORDER BY t.attempt_no, p.phase_order"
        );
        $query->execute(['user_id' => $userId]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    public function findForUser(int $attemptId, int $userId): ?array {
        $query = $this->db->prepare(
            'SELECT * FROM TUG WHERE id = :id AND user_id = :user_id'
        );
        $query->execute(['id' => $attemptId, 'user_id' => $userId]);
        $attempt = $query->fetch();

        return $attempt ?: null;
    }

    public function markProcessing(int $attemptId, int $userId): bool {
        $query = $this->db->prepare(
            'UPDATE TUG SET status = "processing"
             WHERE id = :id AND user_id = :user_id AND status = "uploaded"'
        );
        $query->execute(['id' => $attemptId, 'user_id' => $userId]);
        
        return $query->rowCount() === 1;
    }

    public function markFailed(int $attemptId, int $userId, string $errorMessage): bool {
        $query = $this->db->prepare(
            'UPDATE TUG SET status = "failed", error_message = :error_message
             WHERE id = :id AND user_id = :user_id AND status = "processing"'
        );
        $query->execute(['id' => $attemptId, 'user_id' => $userId, 'error_message' => $errorMessage]);
        
        return $query->rowCount() === 1;
    }
    
    public function saveResult($attemptId, $userId, $phases, $stats, $totalDurationSecs, $modelVersion): bool {
        $this->db->beginTransaction();

        try {
            $updateAttempt = $this->db->prepare(
            'UPDATE TUG SET status = "completed", total_duration_secs = :total_duration_secs, model_version = :model_version, completed_at = CURRENT_TIMESTAMP
             WHERE id = :id AND user_id = :user_id AND status = "processing"'
            );
            $updateAttempt->execute([
                'total_duration_secs' => $totalDurationSecs,
                'model_version' => $modelVersion,
                'id' => $attemptId,
                'user_id' => $userId
            ]);

            if ($updateAttempt->rowCount() !== 1) {
                $this->db->rollBack();
                return false;
            }

            $insertPhase = $this->db->prepare(
                'INSERT INTO TUG_Phases (tug_id, phase_order, phase_name, start_secs, end_secs, duration_secs)
                VALUES (:tug_id, :phase_order, :phase_name, :start_secs, :end_secs, :duration_secs)'
            );

            foreach (array_values($phases) as $index => $phases) {
                $startSecs = $phases['start_secs'];
                $endSecs = $phases['end_secs'];

                $insertPhase->execute([
                    'tug_id' => $attemptId,
                    'phase_order' => $index + 1,
                    'phase_name' => $phases['phase_name'],
                    'start_secs' => $startSecs,
                    'end_secs' => $endSecs,
                    'duration_secs' => $endSecs - $startSecs
                ]);
            }

            $statColumns = [
                'linear_mean', 'linear_q1', 'linear_q2', 'linear_q3', 'linear_std', 'linear_cv', 'linear_peak',
                'angular_mean', 'angular_q1', 'angular_q2', 'angular_q3', 'angular_std', 'angular_cv', 'angular_peak'
            ];

            $columns = implode(', ', $statColumns);
            $placeholders = ':' . implode(', :', $statColumns);

            $insertStats = $this->db->prepare(
                "INSERT INTO TUG_Stats (tug_id, $columns, calculated_at)
                 VALUES (:tug_id, $placeholders, CURRENT_TIMESTAMP)"
            );

            $parameters = ['tug_id' => $attemptId];
            foreach ($statColumns as $column) {
                $parameters[$column] = $stats[$column] ?? null;
            }

            $insertStats->execute($parameters);
            $this->db->commit();
            return true;
        } catch (\Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
        
    }

    public function deleteArchive(int $userId, string $archiveKey): bool {
        $this->db->beginTransaction();

        try {
            foreach (['TUG_Phases', 'TUG_Stats'] as $table) {
                $query = $this->db->prepare(
                    "DELETE FROM $table WHERE tug_id IN (
                        SELECT id FROM TUG WHERE user_id = :user_id AND source_file_path = :archive_key
                    )"
                );
                $query->execute([
                    'user_id' => $userId,
                    'archive_key' => $archiveKey
                ]);
            }
            $query = $this->db->prepare(
                "DELETE FROM TUG WHERE user_id = :user_id AND source_file_path = :archive_key"
            );
            $query->execute([
                'user_id' => $userId,
                'archive_key' => $archiveKey
            ]);

            $deleted = $query->rowCount() > 0;
            
            $this->db->commit();

            return $deleted;
        }
        catch (\Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }

}

?>