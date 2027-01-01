<?php
/** The gate's strict-MySQL AI proposal stage is an explicit local opt-in that runs only with --full, through the existing runner. */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class PremergeMysqlAiStageTest extends TestCase
{
    public function testMysqlAiStageIsOptInFullOnlyAndUsesTheDisposableRunner(): void
    {
        $script = (string) file_get_contents(ROOT_PATH . '/tools/premerge-check.sh');
        self::assertStringContainsString('--mysql-ai) MYSQL_AI="1"', $script);
        self::assertStringContainsString('MYSQL_AI="${PREMERGE_MYSQL_AI:-0}"', $script, 'off unless asked for');
        self::assertStringContainsString('if [ "$MYSQL_AI" = "1" ] && [ "$MODE" = "full" ]; then', $script, 'runs only with --full');
        self::assertStringContainsString('tests/e2e/run-ai-proposals-mysql.ps1', $script);
        self::assertSame(1, preg_match('/if "\$PS_BIN" "\$\{MYSQL_AI_ARGS\[@\]\}" [^\n]*; then\n\s+pass [^\n]*\n\s+else\n\s+fail /', $script), 'a failed run must reach fail() so the gate exits 1');

        foreach (['tests/e2e/run-ai-proposals-mysql.ps1', 'tests/e2e/run-ai-proposals-mysql.js', 'tests/fixtures/ai-proposals-mysql.php'] as $file) {
            self::assertFileExists(ROOT_PATH . '/' . $file);
        }
        $fixture = (string) file_get_contents(ROOT_PATH . '/tests/fixtures/ai-proposals-mysql.php');
        foreach (["'Disposable site required'", "'Disposable connection required'", "'Wrong MySQL datadir'", "'Strict sql_mode required'"] as $guard) {
            self::assertStringContainsString($guard, $fixture);
        }
        $wrapper = (string) file_get_contents(ROOT_PATH . '/tests/e2e/run-ai-proposals-mysql.ps1');
        self::assertStringContainsString("'Connected server is not the owned temporary instance'", $wrapper);
        self::assertStringContainsString("-notlike 'yk-aiprop-mysql-*'", $wrapper, 'cleanup only removes its own data directory');
        self::assertStringContainsString('STRICT_TRANS_TABLES', $wrapper);
    }
}
