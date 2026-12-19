<?php

class AuthService {

    private int $sessionTimeout;

    public function __construct(private UserRepository $userRepository, $sessionTimeout = 3600) {
        $this->sessionTimeout = $sessionTimeout;
        if (session_status() === PHP_SESSION_NONE) {
            ini_set("session.use_strict_mode", "1");
            session_start();
        }
    }

    public function register(string $login, string $password): int {
        $login = mb_strtolower(trim($login));
        
        if ($this->userRepository->findByLogin($login)) {
            throw new Exception('User already exists.');
        }

        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        return $this->userRepository->create($login, $passwordHash);
    }

    public function login(string $login, string $password): bool {
        $login = mb_strtolower(trim($login));
        $user = $this->userRepository->findByLogin($login);

        if (!$user || !password_verify($password, $user['password_hash'])) {
            return false;
        }

        session_regenerate_id(true);
        $_SESSION['user_id'] = $user['id'];
        $_SESSION['last_activity'] = time();
        return true;
    }

    public function check(): bool {
        if (!isset($_SESSION['user_id'])) {
            return false;
        }

        if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity'] > $this->sessionTimeout)) {
            $this->logout();
            return false;
        }

        $_SESSION['last_activity'] = time();

        return true;
    }

    public function user(): ?array {
        if (!$this->check()) {
            return null;
        }
        return $this->userRepository->findById((int) $_SESSION['user_id']);
    }

    public function logout(): void {
    
        $_SESSION = [];

        if (isset($_COOKIE[session_name()])) {
            setcookie(session_name(), '', ['expires' => 1, 'path' => '/']);
        }

        session_destroy();
    }

}

?>