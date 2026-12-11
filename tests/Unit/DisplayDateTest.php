<?php
/**
 * 给访客看的日期按语言显示（2.0.4 国际化第二步）：格式来自语言包，月份名来自语言包，
 * 站长可统一指定预设格式；访客可见的模板不再写死 date('Y-m-d')。
 */

declare(strict_types=1);

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
final class DisplayDateTest extends TestCase
{
    private const AT = 1_790_942_400; // 2026-10-02 12:00 UTC

    /** @param array<string,string> $lang @param array<string,string> $settings */
    private function load(array $lang, array $settings = []): void
    {
        date_default_timezone_set('UTC');
        // 测试引导的 __() 永远返回键名：把取出的生产代码里的 __( 换成带测试文案的 __t(；
        // config() 用引导自带的 $GLOBALS['_test_config']
        $GLOBALS['__test_lang'] = $lang;
        $GLOBALS['_test_config'] = $settings;
        if (!function_exists('__t')) {
            eval('function __t(string $key): string { return $GLOBALS["__test_lang"][$key] ?? $key; }');
        }
        if (function_exists('displayDate')) {
            return;
        }
        $src = (string) file_get_contents(ROOT_PATH . '/includes/functions.php');
        foreach (['/^const DATE_FORMAT_PRESETS = \[.*?^\];$/ms', '/^function displayDate\(.*?^\}$/ms', '/^function formatDatePattern\(.*?^\}$/ms'] as $pattern) {
            self::assertSame(1, preg_match($pattern, $src, $m), $pattern);
            eval(str_replace('__(', '__t(', $m[0]));
        }
    }

    /** @return array<string,string> */
    private function english(): array
    {
        $lang = ['date_format_date' => 'M j, Y', 'date_format_datetime' => 'M j, Y H:i', 'date_format_short' => 'M j'];
        foreach (['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'] as $i => $name) {
            $lang['month_short_' . ($i + 1)] = $name;
        }
        return $lang;
    }

    public function testEachLanguageUsesItsOwnPattern(): void
    {
        $this->load($this->english());
        self::assertSame('Oct 2, 2026', displayDate(self::AT));
        self::assertSame('Oct 2, 2026 12:00', displayDate(self::AT, 'datetime'));
        self::assertSame('Oct 2', displayDate(self::AT, 'short'));
        self::assertSame('Oct 2, 2026', displayDate((string) self::AT), '数字字符串当时间戳');
        self::assertSame('', displayDate(0));
        self::assertSame('', displayDate(null));
    }

    public function testChineseJapaneseAndSpanishStyles(): void
    {
        $this->load(['date_format_date' => 'Y年n月j日', 'month_long_10' => 'octubre']);
        self::assertSame('2026年10月2日', displayDate(self::AT));
        // 西语带字面词要用反斜杠转义（翻译说明里写了）
        self::assertSame('2 de octubre de 2026', formatDatePattern('j \d\e F \d\e Y', self::AT));
        // 指定语言表：设置页给每种启用的语言出示例
        self::assertSame('2. Okt. 2026', formatDatePattern('j. M Y', self::AT, ['month_short_10' => 'Okt.']));
    }

    public function testMissingLanguageKeysFallBackToIsoStyle(): void
    {
        $this->load([]);
        self::assertSame('2026-10-02', displayDate(self::AT));
        self::assertSame('2026-10-02 12:00', displayDate(self::AT, 'datetime'));
        self::assertSame('10-02', displayDate(self::AT, 'short'));
        self::assertSame('Oct 2', formatDatePattern('M j', self::AT), '没有月份名时退回 PHP 英文缩写');
    }

    public function testSiteWidePresetOverridesDateButNotShort(): void
    {
        $this->load($this->english(), ['date_format' => 'd/m/Y']);
        self::assertSame('02/10/2026', displayDate(self::AT));
        self::assertSame('02/10/2026 12:00', displayDate(self::AT, 'datetime'));
        self::assertSame('Oct 2', displayDate(self::AT, 'short'));

        $this->load($this->english(), ['date_format' => '<script>']);
        self::assertSame('Oct 2, 2026', displayDate(self::AT), '不是预设的值不认');
    }

    /**
     * 2.4.0 CI（PR #38，b53b5236）：Linux 上 PHP 函数级 JIT（opcache.jit=1235，setup-php 默认）在调用中途
     * 编译原来的逐字节循环，第 4 次调用多吐字节——日文首页「2026年4月19日」里「月」的后两个字节重复。
     * 每种格式各开一个开 JIT 的子进程、只反复调用这一种格式（与首页上一串日期相同；交替调用不触发），逐个核对。
     * 脚本是刚写的临时文件：opcache.file_update_protection 默认 2 秒内修改过的文件不进缓存、也就不进 JIT，
     * 必须设 0，否则子进程只在解释器里跑、老代码也照样通过。本机 PHP 不带 opcache 时仍核对结果，只是证明力弱些。
     */
    public function testJapaneseAndSpanishDatesStayIntactWhenTheJitCompilesTheFormatter(): void
    {
        $src = (string) file_get_contents(ROOT_PATH . '/includes/functions.php');
        self::assertSame(1, preg_match('/^function formatDatePattern\(.*?^\}$/ms', $src, $m));
        $script = tempnam(sys_get_temp_dir(), 'yk-date-jit-');
        self::assertIsString($script);
        file_put_contents($script, '<?php function __($k) { return $k; }' . "\n" . $m[0] . "\n" . <<<'PHP'
date_default_timezone_set('UTC');
$spanish = ($argv[1] ?? '') === 'es';
$bad = [];
for ($n = 0; $n < 5000 && count($bad) < 3; $n++) {
    $t = 1776556800 + ($n % 40) * 86400;
    if ($spanish) {
        $got = formatDatePattern('j \d\e F \d\e Y', $t, ['month_long_' . date('n', $t) => 'abril']);
        $want = date('j', $t) . ' de abril de ' . date('Y', $t);
    } else {
        $got = formatDatePattern('Y年n月j日', $t);
        $want = date('Y', $t) . '年' . date('n', $t) . '月' . date('j', $t) . '日';
    }
    if ($got !== $want) $bad[] = [$n, bin2hex($got)];
}
echo json_encode(['bad' => $bad, 'jit' => function_exists('opcache_get_status') && (opcache_get_status(false)['jit']['on'] ?? false)]);
PHP);
        try {
            $opcache = extension_loaded('Zend OPcache') ? [] : ['-d', 'zend_extension=opcache'];
            foreach (['ja', 'es'] as $language) {
                $command = array_merge([PHP_BINARY], $opcache, ['-d', 'opcache.enable_cli=1', '-d', 'opcache.jit=1235',
                    '-d', 'opcache.jit_buffer_size=32M', '-d', 'opcache.file_update_protection=0',
                    '-d', 'display_startup_errors=0', $script, $language]);
                $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
                self::assertIsResource($process);
                $out = (string) stream_get_contents($pipes[1]);
                $err = (string) stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                self::assertSame(0, proc_close($process), $err);
                $result = json_decode(trim($out), true);
                self::assertIsArray($result, $out . $err);
                self::assertSame([], $result['bad'], $language . ', JIT ' . ($result['jit'] ? 'on' : 'off') . ': ' . json_encode($result['bad']));
            }
        } finally {
            @unlink($script);
        }
    }

    public function testVisitorTemplatesNoLongerHardCodeTheDateFormat(): void
    {
        foreach (['themes/default/partials/article-card.php', 'themes/default/partials/article-grid-card.php',
            'includes/partials/article-card.php', 'includes/partials/article-grid-card.php', 'includes/partials/search-results.php',
            'views/list/download.php', 'article.php', 'detail.php', 'job_detail.php', 'member/profile.php'] as $file) {
            $src = (string) file_get_contents(ROOT_PATH . '/' . $file);
            self::assertStringNotContainsString("date('Y-m-d", $src, $file);
            self::assertStringContainsString('displayDate(', $src, $file);
        }
        $settings = (string) file_get_contents(ROOT_PATH . '/admin/setting.php');
        self::assertStringContainsString("if (\$format !== '' && !isset(DATE_FORMAT_PRESETS[\$format])) {", $settings, '只收预设');
    }
}
