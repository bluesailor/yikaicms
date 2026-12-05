<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * admin/includes/lang_switcher_edit.php 在各编辑页自己的作用域里执行（require，不是函数）。
 * 它写的变量如果和编辑页后面还要读的变量同名，编辑页的数据就被换掉：2.2.1–2.3.5 里它把
 * 单页编辑页的 $page 换成了译文的正文行，有译文的单页打开后名称、描述是空的（2.4.0 改名修掉）。
 */
final class LangSwitcherScopeTest extends TestCase
{
    public function testTheSwitcherDoesNotOverwriteVariablesTheEditPagesStillRead(): void
    {
        $include = (string) file_get_contents(ROOT_PATH . '/admin/includes/lang_switcher_edit.php');
        // 它写的变量：赋值的左边，以及 foreach 绑定的键和值
        preg_match_all('/\$([A-Za-z_]\w*)\s*(?:\[[^\]]*\]\s*)*=(?![=>])/', $include, $assigned);
        preg_match_all('/\bas\s+(?:\$([A-Za-z_]\w*)\s*=>\s*)?\$([A-Za-z_]\w*)/', $include, $bound);
        $written = array_values(array_unique(array_filter(array_merge($assigned[1], $bound[1], $bound[2]),
            static fn (string $name): bool => $name !== '' && !str_starts_with($name, '_ls_'))));
        self::assertNotContains('page', $written, '语言版本条不能写 $page：单页编辑页用它存当前页面');
        self::assertNotSame([], $written, '没解析出任何变量：检查上面的正则');

        $checked = 0;
        foreach (glob(ROOT_PATH . '/admin/*.php') ?: [] as $file) {
            $source = (string) file_get_contents($file);
            $at = strpos($source, 'lang_switcher_edit.php');
            if ($at === false) continue;
            $checked++;
            $after = substr($source, $at);
            foreach ($written as $name) {
                self::assertDoesNotMatchRegularExpression('/\$' . preg_quote($name, '/') . '\b/', $after,
                    basename($file) . ' 在引入语言版本条之后还读 $' . $name . '，而语言版本条会改写它');
            }
        }
        self::assertGreaterThanOrEqual(7, $checked, '各编辑页都引入语言版本条');
    }
}
