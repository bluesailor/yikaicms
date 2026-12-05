<?php
declare(strict_types=1);

require_once __DIR__ . '/SiteTemplateMarketDownloadException.php';

/**
 * Server-side record of a failed "Preview and import" from the official site template market.
 *
 * The admin only sees a translated message plus a short reference number; the full entry
 * (template, stage, HTTP status, transport kind, byte counts, exception class) goes to
 * storage/logs/error-Ym.log, which support reads under System → Error log. Raw exception
 * text, URLs with queries, credentials and local paths are never written here or shown.
 */
final class SiteTemplateMarketDiagnostics
{
    /** catalog → download (incl. hash) → verify (archive identity) → preview (importer prepare) */
    public const STAGES = ['catalog', 'download', 'verify', 'preview'];

    /**
     * @param array<string,mixed> $item selected catalog entry, or ['slug'=>…, 'version'=>…] from the form
     * @param null|callable(string):void $logger receives the finished log line (tests); defaults to the error log
     * @return array{reference:string,code:string,message_key:string,line:string}
     */
    public static function failure(string $stage, array $item, Throwable $error, ?callable $logger = null): array
    {
        $stage = in_array($stage, self::STAGES, true) ? $stage : 'unknown';
        $raw = $error->getMessage();
        $code = preg_match('/^st_[a-z_]+$/D', $raw) === 1 ? $raw : 'unexpected';
        $reference = bin2hex(random_bytes(4));
        $fields = [
            'ref' => $reference, 'stage' => $stage,
            'slug' => self::token($item['slug'] ?? '', 80), 'version' => self::token($item['version'] ?? '', 20),
            'code' => $code, 'class' => self::className($error),
        ];
        if ($error instanceof SiteTemplateMarketDownloadException) {
            $fields += $error->details();
        }
        $sqlState = self::sqlState($error);
        if ($sqlState !== '') $fields['sqlstate'] = $sqlState;
        $previous = $error->getPrevious();
        if ($previous !== null) $fields['cause'] = self::className($previous);
        $fields['php'] = PHP_VERSION;
        $fields['zip'] = class_exists('ZipArchive', false) ? 'yes' : 'no';
        $fields['curl'] = function_exists('curl_init') ? 'yes' : 'no';
        $parts = [];
        foreach ($fields as $key => $value) {
            if ($value === null || $value === '') continue;
            $parts[] = $key . '=' . (is_int($value) ? (string) $value : self::token($value, 80));
        }
        $line = '[site-template-market] prepare_market failed ' . implode(' ', $parts);
        $logger ??= static function (string $message): void {
            if (class_exists('ErrorHandler', false)) {
                ErrorHandler::log('WARNING', $message, 'admin/site_template_market.php', 0);
            } else {
                error_log($message);
            }
        };
        try { $logger($line); } catch (Throwable) { /* logging must never change the admin's result */ }
        // Known st_* codes keep their own message. Anything else in the download stage is still
        // "download did not complete"; later stages must not blame the network for an importer error.
        $messageKey = $code !== 'unexpected' ? $code : ($stage === 'download' ? 'st_market_download' : 'operation_failed');
        return ['reference' => $reference, 'code' => $code, 'message_key' => $messageKey, 'line' => $line];
    }

    private static function token(mixed $value, int $max): string
    {
        return is_scalar($value) ? substr((string) preg_replace('/[^A-Za-z0-9._:\/+;=-]/', '', (string) $value), 0, $max) : '';
    }

    private static function className(Throwable $error): string
    {
        $class = get_class($error);
        // Anonymous classes embed the defining file path in their name.
        return str_contains($class, '@anonymous') ? 'anonymous' : $class;
    }

    private static function sqlState(Throwable $error): string
    {
        for ($cursor = $error, $depth = 0; $cursor !== null && $depth < 4; $cursor = $cursor->getPrevious(), $depth++) {
            if ($cursor instanceof PDOException) {
                $state = (string) ($cursor->errorInfo[0] ?? $cursor->getCode());
                return preg_match('/^[0-9A-Z]{5}$/D', $state) === 1 ? $state : '';
            }
        }
        return '';
    }
}
