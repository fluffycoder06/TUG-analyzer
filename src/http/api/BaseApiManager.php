<?php

abstract class BaseApiManager {
// Base class for API management, providing common properties and methods for handling API requests.

    public $apiName = '';
    public $requestUri = '';
    public $requestParameters = '';

    protected $method = ''; // HTTP method (GET, POST, PUT, DELETE etc.)
    protected $action = ''; // Action to be performed (e.g., 'fetch', 'create', 'update', 'delete')

    public function __construct() {
        
        
        header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
        header('Content-Type: application/json; charset=utf-8');

        // Separate the path from GET parameters to avoid including query parameters in the request URI
        $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
        $this->requestUri = explode('/', trim($path, '/'));

        $this->method = $_SERVER['REQUEST_METHOD'];
        $this->requestParameters = $this->parseRequestParameters(); // Capture request parameters (GET, POST, etc.)
        $this->action = $this->requestUri[2] ?? '';

        
    }

    // Logic to parse request parameters based on the HTTP method
    private function parseRequestParameters(): array {
        
        // Handle GET requests, return query parameters strictly from the URL
        if ($this->method === 'GET') {
            return $_GET;
        }

        // Handle POST, PUT, PATCH, DELETE requests with JSON payload
        $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
        if (str_contains($contentType, 'application/json')) {
            $rawInput = file_get_contents('php://input');
            $decodedInput = json_decode($rawInput, true);
            return is_array($decodedInput) ? $decodedInput : [];
        }
        
        // Handle POST requests with form data
        if ($this->method === 'POST') {
            return $_POST;
        }

        // Handle PUT, PATCH, DELETE requests with URL-encoded form data
        if ($this->method === 'PUT' || $this->method === 'PATCH' || $this->method === 'DELETE') {
            parse_str(file_get_contents('php://input'), $parsedInput);
            return $parsedInput;
        }

        return [];
        
    }

    protected function response($data, $statusCode = 500) {
        // Send HTTP response with the specified status code and JSON-encoded data
        header('HTTP/1.1 ' . $statusCode . ' ' . $this->requestStatus($statusCode));
        echo json_encode($data);
    }

    private function requestStatus($statusCode) {
        // Define a mapping of HTTP status codes to their corresponding messages
        $statusCodes = [
            200 => 'OK',
            201 => 'Created',
            400 => 'Bad Request',
            401 => 'Unauthorized',
            403 => 'Forbidden',
            404 => 'Not Found',
            500 => 'Internal Server Error',
        ];

        return $statusCodes[$statusCode] ?? "Error";
    }

    protected function getAction() {
        // Determine the action based on the HTTP method and request URI
        $method = $this->method;
        switch ($method) {
            case 'GET':
                return ($this->requestUri) ? 'viewAction' : 'indexAction';
            case 'POST':
                return 'createAction';
            case 'PUT':
                return 'updateAction';
            case 'DELETE':
                return 'deleteAction';
            default:
                return null;
        }
    }

    public function run() {
        // First two segments of the request URI should be 'api' and the API name, otherwise return a 404 error
        if (array_shift($this->requestUri) !== 'api' || array_shift($this->requestUri) !== $this->apiName) {
            http_response_code(404);
            echo json_encode(['error' => 'Endpoint not found']);
            return;
        }

        // Determine the action based on the HTTP method and request URI
        $this->action = $this->getAction();

        // If method is defined in subclass, call it; otherwise, return a 405 Method Not Allowed error
        if ($this->action && method_exists($this, $this->action)) {
            $this->{$this->action}();
        } else {
            http_response_code(405);
            echo json_encode(['error' => 'Method Not Allowed']);
        }

    }

    abstract protected function indexAction();
    abstract protected function viewAction();
    abstract protected function createAction();
    abstract protected function updateAction();
    abstract protected function deleteAction();

}

?>