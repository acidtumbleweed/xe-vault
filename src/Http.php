<?php

namespace XeVault;

/** What both front controllers (public/index.php on this computer, web/public/index.php on a server) say and read. */
final class Http
{
    public static function JsonOut(mixed $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    /** Bytes as they are (an item's text, a file's), then nothing more. */
    public static function RawOut(string $data, string $type = 'application/octet-stream'): never
    {
        http_response_code(200);
        header("Content-Type: $type");
        header('Content-Length: ' . strlen($data));
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo $data;
        exit;
    }

    /** A JSON body as an array (empty when it isn't one). */
    public static function Body(int $max = 200_000): array
    {
        $text = (string)file_get_contents('php://input', false, null, 0, $max + 1);
        if (strlen($text) > $max)
            self::JsonOut(['error' => 'The request is too big.'], 413);
        $data = json_decode($text, true);
        return is_array($data) ? $data : [];
    }

    /** A body of one JSON line + "\n" + bytes: [the line's fields, the bytes]. */
    public static function LineBody(int $max): array
    {
        $text = (string)file_get_contents('php://input', false, null, 0, $max + 1);
        if (strlen($text) > $max)
            self::JsonOut(['error' => 'The request is too big.'], 413);
        $nl = strpos($text, "\n");
        $head = $nl === false ? null : json_decode(substr($text, 0, $nl), true);
        if (!is_array($head))
            self::JsonOut(['error' => 'The request didn\'t arrive in a form xe-vault reads.'], 422);
        $bytes = substr($text, $nl + 1);
        sodium_memzero($text);
        return [$head, $bytes];
    }

    /** True when the request has the header every POST of the page's carries (a form on another site can't send it). */
    public static function FromPage(): bool
    {
        return ($_SERVER['HTTP_X_XE_VAULT'] ?? '') === '1';
    }
}
