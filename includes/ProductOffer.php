<?php
declare(strict_types=1);

/**
 * 产品的起订量与价格区间（2.4.0 路线图 4.5 第 6 项）：可选的产品元数据，存在 metas（owner = product，每个语言行各自一份，
 * 与 price 列同一粒度），不加列、不加表、不迁移。
 *
 *   - 键以下划线开头：扩展字段的键必须以字母开头（ExtFields::KEY_PATTERN），不会撞名；
 *   - metas 属于整站模板的可移植数据（SiteTemplateData::metaOwnerPortable('product')），随产品导出导入；
 *   - 编辑表单的草稿 / 历史版本带 offer 键（ProductEditDraft）；早于 2.4.0 的版本没有这个键，按「保留已发布的值」处理；
 *   - 前台只显示填了的项；价格区间与价格一样只在「显示产品价格」打开时出现。
 */
final class ProductOffer
{
    public const META_MOQ = '_yk_moq';
    public const META_MOQ_UNIT = '_yk_moq_unit';
    public const META_PRICE_RANGE = '_yk_price_range';

    /** 快照里的字段名 => meta 键 */
    public const KEYS = ['moq' => self::META_MOQ, 'moq_unit' => self::META_MOQ_UNIT, 'price_range' => self::META_PRICE_RANGE];

    public const MAX_UNIT = 32;
    public const MAX_PRICE_RANGE = 120;

    /** 编辑表单：起订量两项与价格区间各自有「出现过」标记，没出现在表单里的项（如关了价格显示时的价格区间）保留原值 */
    public const PRESENT_MOQ = '__present_offer_moq';
    public const PRESENT_PRICE = '__present_offer_price';

    /** @return array{moq:string,moq_unit:string,price_range:string} */
    public static function blank(): array
    {
        return ['moq' => '', 'moq_unit' => '', 'price_range' => ''];
    }

    /**
     * 已发布的值（不看私有预览）。
     *
     * @param array<string,mixed>|null $metas 已经读出的这个产品的全部 meta（省一次查询）
     * @return array{moq:string,moq_unit:string,price_range:string}
     */
    public static function published(int $productId, ?array $metas = null): array
    {
        $out = self::blank();
        if ($productId <= 0) return $out;
        if ($metas === null) {
            try {
                $metas = metaModel()->getAllByOwner('product', $productId);
            } catch (\Throwable) {
                return $out;
            }
        }
        foreach (self::KEYS as $field => $key) {
            $out[$field] = trim((string) ($metas[$key] ?? ''));
        }
        return $out;
    }

    /**
     * 前台用的值：管理员私有预览这个产品的某个版本时读那个版本（getMeta() 同一规则），其余读已发布的值。
     *
     * @return array{moq:string,moq_unit:string,price_range:string}
     */
    public static function forDisplay(array $product): array
    {
        $id = (int) ($product['id'] ?? 0);
        $out = self::blank();
        if ($id <= 0) return $out;
        // 正式页（没有后台私有预览）：这个产品的 meta 用 published() 一次读出。每个 getMeta() 是两条语句（表是否存在 + 取值），
        // 三项就是六条；产品详情页有查询预算（tests/e2e/query-budget-sandbox.php）
        if (!defined('YK_ADMIN_DRAFT_PREVIEW')) return self::published($id);
        // 私有预览：逐项走 getMeta()，草稿里有的键（含明确清空的值）用草稿，没有的回退到已发布的值
        foreach (self::KEYS as $field => $key) {
            $out[$field] = trim((string) getMeta('product', $id, $key, ''));
        }
        return $out;
    }

    /**
     * 编辑表单提交 → 新的值（以 $base 为底）。不合法的起订量抛 DomainException（后台按原样显示提示）。
     *
     * @param array{moq?:string,moq_unit?:string,price_range?:string} $base
     * @param array<array-key,mixed> $post
     * @return array{moq:string,moq_unit:string,price_range:string}
     */
    public static function fromPost(array $base, array $post): array
    {
        $out = [
            'moq' => (string) ($base['moq'] ?? ''),
            'moq_unit' => (string) ($base['moq_unit'] ?? ''),
            'price_range' => (string) ($base['price_range'] ?? ''),
        ];
        if (array_key_exists(self::PRESENT_MOQ, $post)) {
            $out['moq'] = self::normalizeQuantity($post['offer_moq'] ?? '');
            $out['moq_unit'] = self::cleanText($post['offer_moq_unit'] ?? '', self::MAX_UNIT);
        }
        if (array_key_exists(self::PRESENT_PRICE, $post)) {
            $out['price_range'] = self::cleanText($post['offer_price_range'] ?? '', self::MAX_PRICE_RANGE);
        }
        return $out;
    }

    /**
     * 起订量：留空 = 不显示；否则必须是大于 0 的数（最多 9 位整数、3 位小数），去掉前导零与多余的小数零。
     * 不接受单位、千分位或文字（单位单独填），避免前台出现编造或含糊的数量。
     */
    public static function normalizeQuantity(mixed $raw): string
    {
        $value = trim(is_scalar($raw) ? (string) $raw : '');
        if ($value === '') return '';
        if (preg_match('/^(\d{1,9})(?:\.(\d{1,3}))?$/D', $value, $m) !== 1) {
            throw new DomainException(__('prod_moq_invalid'));
        }
        $int = ltrim($m[1], '0');
        $frac = rtrim($m[2] ?? '', '0');
        if ($int === '' && $frac === '') throw new DomainException(__('prod_moq_invalid'));
        return ($int === '' ? '0' : $int) . ($frac !== '' ? '.' . $frac : '');
    }

    /** 单行纯文本：去标签与控制字符、压空白、截断 */
    public static function cleanText(mixed $raw, int $max): string
    {
        $value = is_scalar($raw) ? (string) $raw : '';
        $value = strip_tags($value);
        $value = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value);
        $value = trim((string) preg_replace('/\s+/u', ' ', $value));
        return mb_strlen($value) > $max ? mb_substr($value, 0, $max) : $value;
    }

    /**
     * 写回已发布的值：只动变了的键；清空的项删除那一行 meta（不留空字符串）。在调用方的事务里执行。
     *
     * @param array{moq:string,moq_unit:string,price_range:string} $next
     * @param array{moq:string,moq_unit:string,price_range:string} $live
     */
    public static function save(int $productId, array $next, array $live): void
    {
        foreach (self::KEYS as $field => $key) {
            $value = (string) ($next[$field] ?? '');
            if ($value === (string) ($live[$field] ?? '')) continue;
            if ($value === '') {
                metaModel()->del('product', $productId, $key);
            } else {
                metaModel()->set('product', $productId, $key, $value);
            }
        }
    }

    public static function isEmpty(array $offer): bool
    {
        foreach (self::blank() as $field => $_) {
            if (trim((string) ($offer[$field] ?? '')) !== '') return false;
        }
        return true;
    }

    /**
     * 前台显示的起订量文字：「100 pcs」；单位以汉字、假名开头时不加空格（「100件」「100個」）。没填数量 = ''（只填单位不显示）。
     */
    public static function moqText(array $offer): string
    {
        $moq = trim((string) ($offer['moq'] ?? ''));
        if ($moq === '') return '';
        $unit = trim((string) ($offer['moq_unit'] ?? ''));
        if ($unit === '') return $moq;
        return $moq . (preg_match('/^[\p{Han}\p{Hiragana}\p{Katakana}]/u', $unit) === 1 ? '' : ' ') . $unit;
    }
}
