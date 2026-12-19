<?php


class DatabaseManager {

    private PDO $db;

    public function __construct(string $databasePath) {
        $this->db = $this->connect($databasePath);
    }

    // if PDO throws an exception we will catch it in index.php file
    private function connect(string $databasePath): PDO {
        $db = new PDO('sqlite:' . $databasePath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        $db->exec('PRAGMA foreign_keys = ON;');
        return $db;
    }

    public function getConnection(): PDO {
        return $this->db;   
    }
}

?>