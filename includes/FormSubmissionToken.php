<?php

declare(strict_types=1);

final class FormSubmissionToken
{
    public static function sign(string $slug, int $timestamp, string $secret): string
    {
        if ($slug === '' || $timestamp <= 0 || $secret === '') return '';
        return substr(hash_hmac('sha256', $slug . '|' . $timestamp, $secret), 0, 32);
    }

    public static function legacySign(int $timestamp, string $secret): string
    {
        if ($timestamp <= 0 || $secret === '') return '';
        return substr(hash_hmac('sha256', (string) $timestamp, $secret), 0, 16);
    }

    /**
     * 页面签发的上下文（如询盘的产品 ID）。2.4.0 起产品询盘把页面语言一起签进去（$language），
     * 服务端据此记下访客实际所在的页面语言；不带语言的旧签名（缓存里的旧页面）照旧有效。
     */
    public static function contextSign(string $slug, int $entityId, string $secret, string $language = ''): string
    {
        if ($slug === '' || $entityId <= 0 || $secret === '') return '';
        return hash_hmac('sha256', 'form-context|' . $slug . '|' . $entityId . ($language !== '' ? '|lang:' . $language : ''), $secret);
    }

    public static function contextVerify(string $slug, int $entityId, string $signature, string $secret, string $language = ''): bool
    {
        return $signature !== '' && hash_equals(self::contextSign($slug, $entityId, $secret, $language), $signature);
    }

    /** @psalm-suppress PossiblyUnusedMethod Public form endpoint loads this method through includes/functions.php. */
    public static function verify(
        string $slug,
        int $timestamp,
        string $signature,
        string $secret,
        bool $allowLegacy,
        int $maxAge = 0,
        ?int $now = null
    ): bool {
        if ($slug === '' || $timestamp <= 0 || $signature === '' || $secret === '') return false;
        $now ??= time();
        $age = $now - $timestamp;
        if ($age < 0 || ($maxAge > 0 && $age > $maxAge)) return false;
        if (hash_equals(self::sign($slug, $timestamp, $secret), $signature)) return true;
        return $allowLegacy && hash_equals(self::legacySign($timestamp, $secret), $signature);
    }
}
