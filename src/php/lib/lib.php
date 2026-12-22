<?php

use \Firebase\JWT\JWT;

require_once __DIR__ . '/../../../vendor/autoload.php';

// Конфигурация

class AppConfig
{
    public string $appId = '';
    public string $appUid = '';
    public string $secretKey = '';
    public string $appBaseUrl = '';
    public string $dbHost = '';
    public string $dbPort = '';
    public string $dbName = '';
    public string $dbUser = '';
    public string $dbPassword = '';
    public string $dbSchema = '';
    public string $encryptKey = '';
    public string $moyskladVendorApiEndpointUrl = '';
    public string $moyskladJsonApiEndpointUrl = '';

    public function __construct(array $cfg)
    {
        foreach ($cfg as $k => $v) {
            if (!property_exists($this, $k)) {
                continue;
            }

            $this->$k = ($v === null || $v === false) ? '' : (string)$v;
        }
    }
}

$cfg = new AppConfig(require(__DIR__ . '/../config.php'));

function cfg(): AppConfig
{
    return $GLOBALS['cfg'];
}

function appVersion(): string
{
    static $version = null;

    if ($version !== null) {
        return $version;
    }

    $composerJson = dirname(__DIR__, 3) . '/composer.json';
    if (!is_readable($composerJson)) {
        return $version = 'dev';
    }

    $data = json_decode((string)file_get_contents($composerJson), true);
    $version = (is_array($data) && !empty($data['version'])) ? (string)$data['version'] : 'dev';

    return $version;
}

function escHtml($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function normalizeIsAdmin($rawIsAdmin): bool
{
    if (is_bool($rawIsAdmin)) {
        return $rawIsAdmin;
    }

    if (is_string($rawIsAdmin)) {
        return strtoupper(trim($rawIsAdmin)) === 'ALL';
    }

    return false;
}

const USER_CONTEXT_ROLES = ['admin', 'cashier', 'worker', 'individual'];

function parseUserContextRole(mixed $role): string
{
    return is_string($role) && in_array($role, USER_CONTEXT_ROLES, true) ? $role : 'individual';
}

function roleToIsAdmin(string $role): bool
{
    return $role === 'admin';
}

// Хранение пользовательского контекста в сессии.
// Одноразовый токен из requestUserContextToken() нужен только чтобы поднять сессию.
// Дальше backend-запросы авторизуются через contextNonce из активной PHP-сессии.

const USER_CONTEXT_SESSION_KEY = 'userContext';
const USER_CONTEXT_SESSION_TTL_SECONDS = 7200;
const USER_CONTEXT_SESSION_REFRESH_INTERVAL_MS = 5 * 60 * 1000;

function ensureSessionStarted(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $cookieSecure = getenv('SESSION_COOKIE_SECURE');
    $sessionOptions = [
        'gc_maxlifetime' => USER_CONTEXT_SESSION_TTL_SECONDS,
        'cookie_httponly' => true,
        'cookie_samesite' => getenv('SESSION_COOKIE_SAME_SITE') ?: 'None',
        'cookie_secure' => $cookieSecure === false ? true : filter_var($cookieSecure, FILTER_VALIDATE_BOOLEAN),
    ];

    session_start($sessionOptions);
}

function saveActiveUserContextToSession(array $context): array
{
    ensureSessionStarted();

    $previous = normalizeActiveUserContext($_SESSION[USER_CONTEXT_SESSION_KEY] ?? null);
    $uid = trim((string)($context['uid'] ?? ''));
    $accountId = trim((string)($context['accountId'] ?? ''));
    $isAdmin = normalizeIsAdmin($context['isAdmin'] ?? false);

    if ($uid === '' || $accountId === '') {
        throw new InvalidArgumentException('User context requires uid and accountId');
    }

    $now = currentEpochMs();

    if ($previous
        && $previous['uid'] === $uid
        && $previous['accountId'] === $accountId
        && $previous['isAdmin'] === $isAdmin) {
        $contextNonce = $previous['contextNonce'];
        $createdAt = $previous['createdAt'];
    } else {
        $contextNonce = generateContextNonce();
        $createdAt = $now;
    }

    $activeContext = [
        'uid' => $uid,
        'fio' => (string)($context['fio'] ?? ''),
        'accountId' => $accountId,
        'isAdmin' => $isAdmin,
        'contextNonce' => $contextNonce,
        'createdAt' => $createdAt,
        'expiresAt' => $now + USER_CONTEXT_SESSION_TTL_SECONDS * 1000,
    ];

    $_SESSION[USER_CONTEXT_SESSION_KEY] = $activeContext;

    return $activeContext;
}

function loadActiveUserContextFromSession(): ?array
{
    ensureSessionStarted();

    $context = normalizeActiveUserContext($_SESSION[USER_CONTEXT_SESSION_KEY] ?? null);

    if ($context === null) {
        unset($_SESSION[USER_CONTEXT_SESSION_KEY]);
    }

    return $context;
}

function refreshActiveUserContextInSession(array $context): void
{
    ensureSessionStarted();

    $expiresAt = currentEpochMs() + USER_CONTEXT_SESSION_TTL_SECONDS * 1000;
    if ($expiresAt - $context['expiresAt'] < USER_CONTEXT_SESSION_REFRESH_INTERVAL_MS) {
        return;
    }

    $context['expiresAt'] = $expiresAt;
    $_SESSION[USER_CONTEXT_SESSION_KEY] = $context;
}

function getContextNonceFromRequest(): ?string
{
    $contextNonce = requestBodyValue('contextNonce');

    if ($contextNonce === null) {
        return null;
    }

    $contextNonce = trim($contextNonce);

    return $contextNonce === '' ? null : $contextNonce;
}

function resolveBackendContextFromSession(): ?array
{
    $contextNonce = getContextNonceFromRequest();

    if ($contextNonce === null) {
        return null;
    }

    $context = loadActiveUserContextFromSession();

    if (!is_array($context) || $context['contextNonce'] !== $contextNonce) {
        return null;
    }

    refreshActiveUserContextInSession($context);

    $accountId = trim((string)($context['accountId'] ?? ''));
    $uid = trim((string)($context['uid'] ?? ''));

    if ($accountId === '' || $uid === '') {
        return null;
    }

    return [
        'accountId' => $accountId,
        'uid' => $uid,
        'isAdmin' => normalizeIsAdmin($context['isAdmin'] ?? false),
    ];
}

function requestBodyValue(string $name): ?string
{
    if (array_key_exists($name, $_POST)) {
        $value = scalarRequestValue($_POST[$name]);

        if ($value !== null) {
            return $value;
        }
    }

    $jsonBody = requestJsonBody();

    if (array_key_exists($name, $jsonBody)) {
        return scalarRequestValue($jsonBody[$name]);
    }

    return null;
}

function requestJsonBody(): array
{
    // php://input читаем и декодируем один раз на запрос: contextNonce и objectId могут понадобиться разным helper-ам.
    static $jsonBody = null;

    if ($jsonBody !== null) {
        return $jsonBody;
    }

    $jsonBody = [];
    $contentType = (string)($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '');

    if (!isJsonContentType($contentType)) {
        return $jsonBody;
    }

    $rawBody = file_get_contents('php://input');

    if ($rawBody === false || trim($rawBody) === '') {
        return $jsonBody;
    }

    $decoded = json_decode((string)$rawBody, true);

    if (json_last_error() !== JSON_ERROR_NONE) {
        log_message('WARN', 'Failed to decode JSON request body: ' . json_last_error_msg());

        return $jsonBody;
    }

    if (!is_array($decoded) || array_is_list($decoded)) {
        log_message('WARN', 'JSON request body must be an object');

        return $jsonBody;
    }

    $jsonBody = $decoded;

    return $jsonBody;
}

function isJsonContentType(string $contentType): bool
{
    $mediaType = strtolower(trim(explode(';', $contentType, 2)[0]));

    return $mediaType === 'application/json';
}

function scalarRequestValue(mixed $value): ?string
{
    if (is_array($value) || is_object($value) || $value === null) {
        return null;
    }

    return trim((string)$value);
}

function normalizeActiveUserContext(mixed $value): ?array
{
    if (!is_array($value)) {
        return null;
    }

    $accountId = trim((string)($value['accountId'] ?? ''));
    $uid = trim((string)($value['uid'] ?? ''));
    $contextNonce = trim((string)($value['contextNonce'] ?? ''));

    if ($accountId === '' || $uid === '' || $contextNonce === '') {
        return null;
    }

    $now = currentEpochMs();
    $createdAt = is_int($value['createdAt'] ?? null) ? $value['createdAt'] : $now;
    $expiresAt = is_int($value['expiresAt'] ?? null) ? $value['expiresAt'] : $createdAt + USER_CONTEXT_SESSION_TTL_SECONDS * 1000;

    if ($expiresAt <= $now) {
        return null;
    }

    return [
        'uid' => $uid,
        'fio' => (string)($value['fio'] ?? ''),
        'accountId' => $accountId,
        'isAdmin' => normalizeIsAdmin($value['isAdmin'] ?? false),
        'contextNonce' => $contextNonce,
        'createdAt' => $createdAt,
        'expiresAt' => $expiresAt,
    ];
}

function generateContextNonce(): string
{
    return rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
}

function currentEpochMs(): int
{
    return (int)floor(microtime(true) * 1000);
}

// Vendor API 1.0

class VendorApi
{

    // [feature:global-buttons] завершение фоновой операции.
    function completeButtonProcess(string $appId, string $processId, string $text): array
    {
        return makeHttpRequestDetailed(
            'POST', cfg()->moyskladVendorApiEndpointUrl . '/apps/' . rawurlencode($appId) . '/button/complete',
            buildJWT(), json_encode(['asyncProcessId' => $processId, 'notification' => ['text' => $text]]),
            logBody: false, maxRetries: 0);
    }

    /**
     * Меняет одноразовый токен из requestUserContextToken() на контекст пользователя.
     *
     * @return array{ok: bool, status: int, code: ?string, user: ?array{accountId: string, userId: string, userUid: string, role: string}}
     */
    function exchangeUserContext(string $token): array
    {
        $response = makeHttpRequestDetailed(
            'POST',
            cfg()->moyskladVendorApiEndpointUrl . '/context/user',
            buildJWT(),
            json_encode(['token' => $token]),
            false);

        if (!$response['ok']) {
            $status = $response['status'] >= 400 && $response['status'] <= 599 ? $response['status'] : 502;

            return ['ok' => false, 'status' => $status, 'code' => parseZeusErrorCode($response['body']), 'user' => null];
        }

        $user = normalizeUserContext($response['body']);

        if ($user === null) {
            log_message('WARN', 'Vendor API returned an invalid user context response');

            return ['ok' => false, 'status' => 502, 'code' => null, 'user' => null];
        }

        return ['ok' => true, 'status' => $response['status'], 'code' => null, 'user' => $user];
    }

    /**
     * Мобильное окно: хост не поддерживает user-context, сотрудник берется по contextKey из URL.
     * Ответ — сотрудник МоегоСклада (uid, shortFio, accountId, permissions) или null, если ключ устарел.
     */
    function context(string $contextKey): mixed
    {
        return $this->request('POST', '/context/' . rawurlencode($contextKey));
    }

    function updateAppStatus(string $appId, string $accountId, string $status): mixed
    {
        return $this->request('PUT',
            "/apps/$appId/$accountId/status",
            "{\"status\": \"$status\"}");
    }

    private function request(string $method, string $path, mixed $body = null): mixed
    {
        return makeHttpRequest(
            $method,
            cfg()->moyskladVendorApiEndpointUrl . $path,
            buildJWT(),
            $body);
    }
}

function normalizeUserContext(mixed $body): ?array
{
    if (!is_object($body)) {
        return null;
    }

    $accountId = trim((string)($body->accountId ?? ''));
    $userId = trim((string)($body->userId ?? ''));
    $userUid = trim((string)($body->userUid ?? ''));

    if ($accountId === '' || $userId === '' || $userUid === '') {
        return null;
    }

    return [
        'accountId' => $accountId,
        'userId' => $userId,
        'userUid' => $userUid,
        'role' => parseUserContextRole($body->role ?? null),
    ];
}

function parseZeusErrorCode(mixed $body): ?string
{
    if (!is_object($body)) {
        return null;
    }

    if (isset($body->errors) && is_array($body->errors) && isset($body->errors[0]->code)) {
        return (string)$body->errors[0]->code;
    }

    return isset($body->code) ? (string)$body->code : null;
}

function makeHttpRequest(string $method, string $url, string $bearerToken, mixed $data = null, bool $rateLimited = false): mixed
{
    $response = makeHttpRequestDetailed($method, $url, $bearerToken, $data, rateLimited: $rateLimited);

    if ($response['status'] === 0) {
        return null;
    }

    if ($response['status'] >= 400) {
        log_message('WARN', "HTTP {$response['status']} for $method $url");

        return null;
    }

    if ($response['raw'] === '') {
        return $response['ok'];
    }

    if ($response['body'] === null) {
        log_message('WARN', "Failed to decode JSON for $method $url");

        return null;
    }

    return $response['body'];
}

const HTTP_MAX_RETRIES = 10;
const HTTP_RETRY_BASE_MS = 250;
const HTTP_TIMEOUT_MS = 30_000;
const SCENARIO_OBJECT_BUDGET_MS = 5_000;

/**
 * @param ?int $budgetMs общий бюджет на ожидание лимитера и сам запрос: если слот не откроется вовремя,
 *   запрос не отправляется и возвращается как транспортная ошибка.
 * @return array{ok: bool, status: int, body: mixed, raw: string, retries: int}
 *   status 0 означает транспортную ошибку; retries считает повторы после HTTP 429.
 */
function makeHttpRequestDetailed(string $method, string $url, string $bearerToken, mixed $data = null,
    bool $logBody = true, bool $rateLimited = false, int $maxRetries = HTTP_MAX_RETRIES, ?int $budgetMs = null): array
{
    $gate = $rateLimited ? new LognexRateLimitGate(cfg()->moyskladJsonApiEndpointUrl, $bearerToken) : null;
    // POST (в том числе обмен одноразового user-context токена) повторять нельзя.
    $maxRetries = in_array(strtoupper($method), ['GET', 'HEAD', 'OPTIONS', 'PUT', 'DELETE'], true)
        ? $maxRetries : 0;
    $lognexRetries = 0;
    $delayMs = 0;

    for ($attempt = 0; ; $attempt++) {
        $waitMs = $gate ? $gate->reserveDelay($delayMs, $budgetMs) : $delayMs;
        if ($waitMs < 0) {
            log_message('WARN', "Skipped $method $url: rate limit wait exceeds budget of {$budgetMs} ms");
            return ['ok' => false, 'status' => 0, 'body' => null, 'raw' => '', 'retries' => $lognexRetries];
        }
        if ($waitMs > 0) {
            usleep($waitMs * 1000);
        }

        $timeoutMs = $budgetMs === null ? HTTP_TIMEOUT_MS : min(HTTP_TIMEOUT_MS, $budgetMs - $waitMs);
        $response = executeHttpRequest($method, $url, $bearerToken, $data, $logBody, $timeoutMs);
        $status = $response['status'];
        $retryAfterMs = nonNegativeIntegerHeader($response['headers'], 'x-lognex-retry-after');
        if ($gate) {
            $gate->observe($status, $response['headers']);
        }

        if ($attempt >= $maxRetries || !in_array($status, [0, 429, 502, 503, 504], true)) {
            unset($response['headers']);
            $response['retries'] = $lognexRetries;
            return $response;
        }

        if ($status === 429) {
            $lognexRetries++;
        }
        $delayMs = $status === 429 && $retryAfterMs !== null
            ? ($gate ? 0 : $retryAfterMs)
            : HTTP_RETRY_BASE_MS * ($attempt + 1);
        log_message('WARN', 'Retry attempt ' . ($attempt + 2) . " for $method $url, status: $status");
    }
}

function nonNegativeIntegerHeader(array $headers, string $name): ?int
{
    $value = $headers[$name] ?? null;
    if (!is_string($value) || !preg_match('/^[0-9]+$/D', $value)) {
        return null;
    }

    $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    return $number === false ? null : $number;
}

function executeHttpRequest(string $method, string $url, string $bearerToken, mixed $data, bool $logBody, int $timeoutMs): array
{
    $curl = curl_init($url);
    $headers = ['Authorization: Bearer ' . $bearerToken, 'Accept-Encoding: gzip'];
    $responseHeaders = [];

    if ($data) {
        $headers[] = 'Content-type: application/json';
    }

    log_message('DEBUG', "Request: $method $url" . print_r($headers, true) . ($logBody ? print_r($data, true) : ''));

    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_TIMEOUT_MS => $timeoutMs,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_ENCODING => '',
        CURLOPT_HEADER => true,
        CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
            // После redirect или 100 Continue учитываем только заголовки последнего ответа.
            if (str_starts_with($line, 'HTTP/')) {
                $responseHeaders = [];
            } elseif (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $responseHeaders[strtolower(trim($name))] = trim($value);
            }
            return strlen($line);
        },
    ];

    if ($method !== 'GET' && $data !== null) {
        $options[CURLOPT_POSTFIELDS] = is_array($data) ? http_build_query($data) : $data;
    }

    curl_setopt_array($curl, $options);
    $response = curl_exec($curl);
    $error = curl_error($curl);
    $info = curl_getinfo($curl);
    curl_close($curl);

    if ($error) {
        log_message('ERROR', "Response error: $error");
        return ['ok' => false, 'status' => 0, 'body' => null, 'raw' => '', 'headers' => []];
    }

    $statusCode = (int)($info['http_code'] ?? 0);
    $headerSize = (int)($info['header_size'] ?? 0);
    $body = substr((string)$response, $headerSize);
    log_message('DEBUG', "Response: $method $url\n" . ($logBody ? $response : substr((string)$response, 0, $headerSize)));

    $decoded = null;
    if ($body !== '') {
        $decoded = json_decode($body);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $decoded = null;
        }
    }

    return [
        'ok' => $statusCode >= 200 && $statusCode < 300,
        'status' => $statusCode,
        'body' => $decoded,
        'raw' => $body,
        'headers' => $responseHeaders,
    ];
}

$vendorApi = new VendorApi();

function vendorApi(): VendorApi
{
    return $GLOBALS['vendorApi'];
}

function buildJWT(): string
{
    $token = [
        'sub' => cfg()->appUid,
        'iat' => time(),
        'exp' => time() + 300,
        'jti' => bin2hex(random_bytes(32)),
    ];

    return JWT::encode($token, cfg()->secretKey, 'HS256');
}

// JSON API 1.2

class JsonApi
{

    private string $accessToken;

    function __construct(string $accessToken)
    {
        if (empty($accessToken)) {
            throw new RuntimeException('JsonApi requires a valid access token. Reinstall the application.');
        }

        $this->accessToken = $accessToken;
    }

    function stores(): mixed
    {
        return makeHttpRequest(
            'GET',
            cfg()->moyskladJsonApiEndpointUrl . '/entity/store',
            $this->accessToken, rateLimited: true);
    }

    /** @return array{stores: mixed, retries: int} */
    function storesWithRetries(): array
    {
        $response = makeHttpRequestDetailed(
            'GET',
            cfg()->moyskladJsonApiEndpointUrl . '/entity/store',
            $this->accessToken, rateLimited: true);

        return ['stores' => $response['ok'] ? $response['body'] : null, 'retries' => $response['retries']];
    }

    function getObject(string $entity, string $objectId): mixed
    {
        return makeHttpRequest(
            'GET',
            cfg()->moyskladJsonApiEndpointUrl . "/entity/$entity/$objectId",
            $this->accessToken, rateLimited: true);
    }

    /**
     * Сценарий отвечает МоемуСкладу не дольше 10 секунд, поэтому объект запрашивается один раз
     * и с общим бюджетом времени на ожидание лимитера и сам запрос.
     *
     * @return array{ok: bool, status: int, body: mixed, raw: string, retries: int}
     */
    function getScenarioObject(string $entity, string $objectId): array
    {
        return makeHttpRequestDetailed(
            'GET',
            cfg()->moyskladJsonApiEndpointUrl . "/entity/$entity/$objectId",
            $this->accessToken, rateLimited: true, maxRetries: 0, budgetMs: SCENARIO_OBJECT_BUDGET_MS);
    }

}

function jsonApi(): JsonApi
{
    if (empty($GLOBALS['jsonApi'])) {
        $GLOBALS['jsonApi'] = new JsonApi(AppInstance::get()->accessToken ?? '');
    }

    return $GLOBALS['jsonApi'];
}

// Логирование

const LOG_LEVELS = [
    'DEBUG' => 1,
    'INFO' => 2,
    'WARN' => 3,
    'ERROR' => 4
];

function log_message(string $level, string $message): void
{
    if (LOG_LEVELS[$level] >= LOG_LEVELS[LOG_LEVEL]) {
        $message = redactSensitiveLogMessage($message);
        $log_entry = sprintf(
            "[%s][%s] %s\n",
            date('Y-m-d H:i:s'),
            $level,
            $message
        );

        // Пишем логи в stderr для Docker.
        file_put_contents('php://stderr', $log_entry, FILE_APPEND);
    }
}

function redactSensitiveLogMessage(string $message): string
{
    $redacted = preg_replace('~(?i)((?:contextKey|contextNonce)=)([^&\s]+)~', '$1<redacted>', $message);
    if ($redacted !== null) {
        $message = $redacted;
    }

    $redacted = preg_replace('~(?i)(Authorization:\s*Bearer\s+)[^\s]+~', '$1<redacted>', $message);
    if ($redacted !== null) {
        $message = $redacted;
    }

    $redacted = preg_replace('~(?i)(["\']?token["\']?\s*[:=]\s*)(["\']?)[^"\'&,\s}]+(\2)~', '$1$2<redacted>$3', $message);
    if ($redacted !== null) {
        $message = $redacted;
    }

    return $message;
}

// Состояние AppInstance

$currentAppInstance = null;

class AppInstance
{

    const UNKNOWN = 0;
    const SETTINGS_REQUIRED = 1;
    const SUSPENDED = 2;
    // Решение удалено с аккаунта, но настройки сохранены для возможной повторной установки
    const UNINSTALLED = 4;
    const ACTIVATED = 100;

    public string $appId;
    public string $accountId;
    public ?string $infoMessage = null;
    public ?string $store = null;

    public ?string $accessToken = null;

    public int $status = AppInstance::UNKNOWN;

    static function get(): AppInstance
    {
        $app = $GLOBALS['currentAppInstance'];

        if (!$app) {
            throw new InvalidArgumentException("There is no current app instance context");
        }

        return $app;
    }

    public function __construct(string $appId, string $accountId)
    {
        $this->appId = $appId;
        $this->accountId = $accountId;
    }

    function getStatusName(): ?string
    {
        return match ($this->status) {
            self::SETTINGS_REQUIRED => 'SettingsRequired',
            self::ACTIVATED => 'Activated',
            default => null,
        };
    }

    function persist(): void
    {
        appInstanceRepository()->persist($this);
    }

    // Полностью удаляет установку вместе с настройками. Использовать вместо uninstall(),
    // если политика хранения данных требует удалять настройки при отключении решения от аккаунта.
    function delete(): void
    {
        appInstanceRepository()->delete($this->appId, $this->accountId);
    }

    // Помечает установку удаленной, сохраняя настройки. Использовать при получении DELETE с причиной Uninstall.
    function uninstall(): void
    {
        appInstanceRepository()->deactivate($this->appId, $this->accountId, self::UNINSTALLED);
    }

    // Деактивирует решение, сохраняя настройки. Использовать при получении DELETE с причиной Suspend.
    function suspend(): void
    {
        appInstanceRepository()->deactivate($this->appId, $this->accountId, self::SUSPENDED);
    }

    static function loadApp(string $accountId): AppInstance
    {
        return self::load(cfg()->appId, $accountId);
    }

    static function load(string $appId, string $accountId): AppInstance
    {
        $app = appInstanceRepository()->load($appId, $accountId);

        $GLOBALS['currentAppInstance'] = $app;

        return $app;
    }
}

/**
 * Состояние решения для карточки статуса в основном iframe: данные страницы и ответ utils/update-settings.php.
 *
 * @return array{badge: string, title: string, showDetails: bool, infoMessage: string, store: string}
 */
function describeAppStatus(AppInstance $app): array
{
    $isSettingsRequired = $app->status !== AppInstance::ACTIVATED;

    return [
        'badge' => $isSettingsRequired ? 'orange' : 'green',
        'title' => $isSettingsRequired ? 'Требуется настройка' : 'Решение готово к работе',
        'showDetails' => !$isSettingsRequired,
        'infoMessage' => $app->infoMessage ?? '',
        'store' => $app->store ?? '',
    ];
}

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/rate-limit.php';
require_once __DIR__ . '/app-repo.php';
require_once __DIR__ . '/jwt-repo.php';

$appInstanceRepository = new AppInstancePostgresRepository();
$jwtRepository = new JwtPostgresRepository();

function appInstanceRepository(): AppInstancePostgresRepository
{
    return $GLOBALS['appInstanceRepository'];
}

function jwtRepository(): JwtPostgresRepository
{
    return $GLOBALS['jwtRepository'];
}
