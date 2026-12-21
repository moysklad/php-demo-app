<?php

require_once __DIR__ . '/../lib/lib.php';

function processButtonClick(string $buttonName, string $extensionPoint, ?string $objectId = null, mixed $user = null): array
{
    // [feature:global-buttons] Одни и те же кнопки доступны в документе и глобальном меню.
    $isGlobal = $extensionPoint === 'global.application.menu';

    if ($buttonName === 'show-notification') {
        $role = is_object($user) ? ($user->role ?? 'unknown') : 'unknown';
        $text = $isGlobal
            ? 'Кнопка нажата в глобальном меню решений'
            : "Кнопка нажата в '$extensionPoint' для объекта с ИД '$objectId' пользователем с ролью $role";
        return ['action' => 'showNotification', 'params' => ['text' => $text]];
    } elseif ($buttonName === 'navigate-to') {
        $url = $isGlobal ? 'https://www.moysklad.ru/' : 'https://api.whatsapp.com/send/?phone=%2B79127775533';
        return ['action' => 'navigateTo', 'params' => ['url' => $url]];
    } elseif ($buttonName === 'show-popup') {
        return [
            'action' => 'showPopup',
            'params' => [
                'popupName' => 'some-popup',
                'popupParameters' => ['paramStr' => 'Hello', 'paramInt' => 777]
            ]
        ];
    }

    return [];
}

function processListButtonClick(string $buttonName, string $extensionPoint, iterable $objects): array
{
    if ($buttonName === 'show-notification') {
        $items = [];

        foreach ($objects as $item) {
            if (is_object($item) && isset($item->id)) {
                $items[] = "'$item->id'";
            }
        }

        return [
            'action' => 'showNotification',
            'params' => [
                'text' => "Кнопка нажата в '$extensionPoint' для объектов " . implode(', ', $items)
            ]
        ];
    }

    return [];
}

// [feature:global-buttons] Фоновая операция из глобального меню решений.
function startAsyncButton(string $appId): void
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    $processId = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    $body = json_encode([
        'action' => 'showNotification',
        'params' => ['text' => 'Фоновая операция запущена', 'asyncProcessId' => $processId],
        'async' => true,
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

    ignore_user_abort(true);
    header('Content-Length: ' . strlen($body));
    header('Connection: close');
    echo $body;

    // Отправляем ответ до работы; PHP worker остается занят до ее завершения.
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } else {
        while (ob_get_level() > 0) {
            if (!ob_end_flush()) {
                break;
            }
        }
        flush();
    }

    try {
        sleep(15);
        $response = vendorApi()->completeButtonProcess(
            $appId, $processId, 'Фоновая операция из глобального меню решений завершена'
        );
        if (!$response['ok']) {
            log_message('ERROR', "Global button completion failed processId=$processId status={$response['status']}");
        }
    } catch (Throwable $error) {
        log_message('ERROR', "Global button job failed processId=$processId errorType=" . get_class($error));
    }
}
