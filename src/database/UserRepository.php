<?php

class UserRepository {

    private PDO $db;

    public function __construct(DatabaseManager $databaseManager) {
        $this->db = $databaseManager->getConnection();
    }

    public function findById(int $id): ?array {
        $query = $this->db->prepare(
            'SELECT id, login, role FROM Users WHERE id = :id'
        );
        $query->execute(['id' => $id]);
        $user = $query->fetch();

        return $user ?: null;
    }

    public function findByLogin(string $login): ?array {
        $query = $this->db->prepare(
            'SELECT id, login, role, password_hash FROM Users WHERE login = :login'
        );
        $query->execute(['login' => $login]);
        $user = $query->fetch();

        return $user ?: null;
    }

    public function create(string $login, string $passwordHash): int {
        $query = $this->db->prepare(
            'INSERT INTO Users (login, password_hash, created_at)
             VALUES (:login, :password_hash, CURRENT_TIMESTAMP)'
        );
        $query->execute(['login' => $login, 'password_hash' => $passwordHash]);

        return (int) $this->db->lastInsertId();
    }

    public function updateLogin(int $userId, string $login): bool {
        $query = $this->db->prepare(
            'UPDATE Users SET login = :login WHERE id = :id'
        );
        $query->execute(['login' => $login, 'id' => $userId]);

        return $query->rowCount() === 1;
    }

    public function updatePasswordHash(int $userId, string $passwordHash): bool {
        $query = $this->db->prepare(
            'UPDATE Users SET password_hash = :password_hash WHERE id = :id'
        );
        $query->execute(['password_hash' => $passwordHash, 'id' => $userId]);

        return $query->rowCount() === 1;
    }

    public function delete(int $userId): bool {
        $this->db->beginTransaction();
        
        try {

            foreach (['TUG_Phases', 'TUG_Stats'] as $table) {
                $query = $this->db->prepare(
                    "DELETE FROM $table WHERE tug_id IN (SELECT id FROM TUG WHERE user_id = ?)"
                );
                $query->execute([$userId]);
            }

            $this->db->prepare(
                'DELETE FROM TUG WHERE user_id = ?'
            )->execute([$userId]);

            $query = $this->db->prepare(
                'DELETE FROM Users WHERE id = ?'
            );
            $query->execute([$userId]);
            
            $deleted = $query->rowCount() === 1;
            $this->db->commit();
            return $deleted;

        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
    
}


?>