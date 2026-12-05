<?php
declare(strict_types=1);

/**
 * A market package download that did not finish. The message stays a translation key
 * (st_market_download / st_market_hash) so callers keep their existing handling; details()
 * is for the server log only (HTTP status, transport error kind, expected vs received bytes).
 */
final class SiteTemplateMarketDownloadException extends RuntimeException
{
    /** @param array<string,int|string|null> $details */
    public function __construct(string $code, private readonly array $details)
    {
        parent::__construct($code);
    }

    /** @return array<string,int|string|null> */
    public function details(): array
    {
        return $this->details;
    }
}
