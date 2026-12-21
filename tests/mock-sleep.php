<?php

if (!function_exists('sleep')) {
    function sleep(int $seconds): int
    {
        $delayFile = session_save_path() . '/button-delay';
        if (is_file($delayFile)) {
            // Тест фоновой кнопки снимает блокировку после получения HTTP-ответа.
            file_put_contents($delayFile, (string)$seconds, LOCK_EX);
        } else {
            usleep($seconds * 1_000_000);
        }
        return 0;
    }
}
