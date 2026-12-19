<?php

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if (PHP_SAPI === 'cli-server' && str_starts_with($path,'/assets/') && is_file(__DIR__.$path)) {
    return false;
}

$root = dirname(__DIR__);

$config = require "$root/config.php";

$importpaths = [
    'database/DatabaseManager',
    'database/UserRepository',
    'database/TugRepository',
    'database/auth',
    'import/ArchiveExtractor',
    'analysis/run',
    'http/api/UserApi',
    'http/api/TugApi'
];

foreach ($importpaths as $file) require_once "$root/src/$file.php";

try {
    
    $manager = new DatabaseManager($config['database']);
    $db = $manager->getConnection();

    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Strict',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off', 'path' => '/'
    ]);

    $users = new UserRepository($manager);
    $auth = new AuthService($users, $config['session_timeout']);

    if (str_starts_with($path,'/api/')) {

        if ($_SERVER['REQUEST_METHOD'] !== 'GET' && ($_SERVER['HTTP_X_TUG_REQUEST'] ?? '') !== '1') {
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode(['error' => 'Недопустимый запрос']);
            return;
        }

        $name = explode('/', trim($path, '/'))[1] ?? '';

        if ($name === 'UserApi') {
            (new UserApi($auth, $users))->run();
        }
        elseif ($name === 'TugApi') {
            (new TugApi($auth, new TugRepository($db), $db, $config))->run();
        }
        else {
            http_response_code(404);
            echo json_encode(['error' => 'API не найден']);
        }
        return;
    }
    
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);
        return;
    }
    
    if (in_array($path, ['/login', '/register'])) {
        if ($auth->check()) {
            header('Location: /');
            return;
        }
        readfile("$root/views/auth.html");
        return;
    }
    
    if (in_array($path,['/', '/upload', '/settings'])) {
        if ($path !== '/' && !$auth->check()) {
            header('Location: /login');
            return;
        }
        readfile("$root/views/home.html");
        return;
    }
    
    http_response_code(404);
    echo 'Страница не найдена';
}
catch (Throwable $e) {

    error_log((string)$e);
    http_response_code($e instanceof InvalidArgumentException ? 400 : 500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(
        [
            'error' => $e instanceof InvalidArgumentException
            ? $e->getMessage()
            : 'Ошибка сервера. Проверьте журнал PHP.'
        ],
        JSON_UNESCAPED_UNICODE
    );
}
