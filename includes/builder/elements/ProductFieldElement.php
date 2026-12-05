<?php
/** Dynamic product fields reuse existing elements and their style controls. */
declare(strict_types=1);

final class ProductFieldElement extends AbstractElement
{
    /** 允许的字段。前 4 个为核心数据字段，后 4 个为派生业务字段（相册/参数/上下篇/相关）。 */
    private const LABEL_KEYS = [
        'title' => 'blox_product_title',
        'image' => 'blox_product_image',
        'content' => 'blox_product_content',
        'button' => 'blox_product_button',
        'gallery' => 'blox_product_gallery',
        'specs' => 'blox_product_specs',
        'prev-next' => 'blox_product_prev_next',
        'related' => 'blox_product_related',
        'highlights' => 'blox_product_highlights',
    ];

    public function __construct(private string $field) {}

    private function delegate(): AbstractElement
    {
        return match ($this->field) {
            'title' => new HeadingElement(),
            'image' => new ImageElement(),
            'button' => new ButtonElement(),
            default => new TextElement(),
        };
    }

    public function type(): string { return 'product-' . $this->field; }

    public function label(): string
    {
        return __(self::LABEL_KEYS[$this->field] ?? 'blox_product_content');
    }
    public function icon(): string { return $this->delegate()->icon(); }
    public function category(): string { return 'dynamic'; }
    public function isDynamic(): bool { return true; }
    public function paletteVisible(string $context = 'page'): bool { return $context === 'product-detail'; }
    public function backgroundRenderStrategy(): string { return $this->delegate()->backgroundRenderStrategy(); }

    public function controls(): array
    {
        $controls = [];
        // 详情主图的比例与填充（2.3.1）：换成产品图那一套（多了跟随排版、自定义）；
        // 跟随排版＝按原图显示，与升级前一致
        $imageFrame = $this->field === 'image' ? BloxImageFraming::productControls([], 'blox_pimg_help_detail', true) : [];
        foreach ($this->delegate()->controls() as $control) {
            $key = $control['key'];
            if (str_starts_with($key, 'site_') || str_starts_with($key, 'loop_')
                || in_array($key, ['html', 'src', 'alt', 'url'], true)
                || ($key === 'text' && $this->field !== 'button')) continue;
            if ($key === 'level') $control['default'] = 'h1';
            if ($key === 'text') $control['default'] = __('blox_product_link_label');
            if ($imageFrame !== [] && $key === 'image_ratio') {
                array_push($controls, $imageFrame[0], $imageFrame[1], $imageFrame[2]);
                continue;
            }
            if ($imageFrame !== [] && $key === 'image_fit') {
                $controls[] = $imageFrame[3];
                continue;
            }
            $controls[] = $control;
        }
        if ($this->field === 'specs') {
            // 2.3.4：表格（默认，与以前相同）或定义列表 <dl>
            array_unshift($controls, ['key' => 'spec_markup', 'type' => 'select', 'label' => __('blox_product_specs_markup'),
                'default' => 'table', 'options' => [
                    'table' => __('blox_product_specs_markup_table'),
                    'dl' => __('blox_product_specs_markup_dl'),
                ]]);
        }
        if ($this->field === 'gallery') {
            array_unshift($controls, ['key' => 'gallery_layout', 'type' => 'select', 'label' => __('blox_product_gallery_layout'),
                'default' => 'grid', 'options' => [
                    'grid' => __('blox_product_gallery_layout_grid'),
                    'thumbs' => __('blox_product_gallery_layout_thumbs'),
                ]]);
            // 相册大图的比例与填充（2.3.1）：默认跟随排版＝方形；缩略图条不变
            array_push($controls, ...BloxImageFraming::productControls([], 'blox_pimg_help_detail'));
        }
        return self::withoutOrphanedRules($controls);
    }

    public function render(array $data, string $children = ''): string
    {
        $product = ProductTemplateDocument::currentProduct();
        if ($product === null) return '';
        // Ignore forged static/binding fields, including those in old imported documents.
        foreach (array_keys($data) as $key) {
            if (str_starts_with((string) $key, 'site_') || str_starts_with((string) $key, 'loop_')) unset($data[$key]);
        }
        unset($data['_responsive_image_field'], $data['_responsive_image_fallback']);
        $context = ProductTemplateDocument::currentProduct() ?? [];
        $title = (string) ($context['title'] ?? '');

        switch ($this->field) {
            case 'gallery':
                // 相册：只列控制器解析出的真实图片组；没有图不渲染占位（与原生「无图占位」区分：
                // 动态元素缺失时整块隐藏，由模板作者决定要不要放占位元素）
                $images = [];
                foreach (is_array($context['images'] ?? null) ? $context['images'] : [] as $candidate) {
                    if (is_string($candidate) && $candidate !== '') $images[] = $candidate;
                }
                if ($images === []) return '';
                if (($data['gallery_layout'] ?? 'grid') === 'thumbs' && count($images) > 1) {
                    $data['html'] = $this->galleryWithThumbs($images, $title, $data);
                    break;
                }
                $frame = self::galleryFrame($data, 'object-cover');
                $items = [];
                foreach ($images as $image) {
                    // 锚点带原图 href：PhotoSwipe 接管时用它做大图，脚本缺失时退化为普通链接
                    $items[] = '<a href="' . e($image) . '" data-yk-gallery-item'
                        . ' data-yk-gallery-full="' . e($image) . '"'
                        . ' data-yk-gallery-alt="' . e($title) . '"'
                        . ' aria-label="' . e(__('blox_product_gallery_zoom')) . '"'
                        . $frame['anchor']
                        . '<img alt="' . e($title) . '" loading="lazy" decoding="async" '
                        . responsiveImageAttributes($image, 'medium', '(min-width: 1024px) 25vw, 50vw')
                        . $frame['img'] . '></a>';
                }
                if ($items === []) return '';
                $data['html'] = '<div class="yk-product-gallery grid grid-cols-2 md:grid-cols-3 gap-3" data-yk-gallery>'
                    . implode('', $items) . '</div>';
                break;

            case 'specs':
                // 2.3.4：结构化参数在前（data-spec 带参数代码），旧规格行在后；只有旧规格的产品输出与以前逐字节相同
                $items = [];
                foreach (is_array($context['spec_rows'] ?? null) ? $context['spec_rows'] : [] as $row) {
                    if (is_array($row)) $items[] = [(string) ($row['label'] ?? ''), (string) ($row['value'] ?? ''), (string) ($row['code'] ?? '')];
                }
                foreach (is_array($context['specs'] ?? null) ? $context['specs'] : [] as $spec) {
                    if (is_array($spec)) $items[] = [(string) ($spec['name'] ?? ''), (string) ($spec['value'] ?? ''), null];
                }
                if ($items === []) return '';   // 无参数不上空表
                $dl = ($data['spec_markup'] ?? 'table') === 'dl';
                $rows = [];
                foreach ($items as [$name, $value, $code]) {
                    $attr = $code !== null ? ' data-spec="' . e($code) . '"' : '';
                    $rows[] = $dl
                        ? '<div class="flex gap-4 py-2"' . $attr . '><dt class="w-1/4 text-gray-500 font-medium">' . e($name) . '</dt><dd>' . e($value) . '</dd></div>'
                        : '<tr' . $attr . '><td class="py-2 w-1/4 text-gray-500 font-medium">' . e($name) . '</td><td class="py-2">' . e($value) . '</td></tr>';
                }
                $data['html'] = $dl
                    ? '<dl class="yk-product-specs divide-y">' . implode('', $rows) . '</dl>'
                    : '<table class="w-full"><tbody class="divide-y">' . implode('', $rows) . '</tbody></table>';
                break;

            case 'highlights':
                // 2.4.0：首屏要点（价格区间、起订量、关键参数），与原生详情页同一份输出；什么都没有时整块不出
                require_once ROOT_PATH . '/includes/product_highlights.php';
                $html = renderProductHighlights(is_array($context['spec_rows'] ?? null) ? $context['spec_rows'] : [],
                    is_array($context['offer'] ?? null) ? $context['offer'] : []);
                if ($html === '') return '';
                $data['html'] = $html;
                break;

            case 'prev-next':
                $links = [];
                $prev = is_array($context['prev'] ?? null) ? $context['prev'] : null;
                $next = is_array($context['next'] ?? null) ? $context['next'] : null;
                if ($prev !== null && trim((string) ($prev['title'] ?? '')) !== '') {
                    $links[] = '<a href="' . e(productUrl($prev)) . '">' . e(__('detail_prev_product')) . '：'
                        . e((string) $prev['title']) . '</a>';
                }
                if ($next !== null && trim((string) ($next['title'] ?? '')) !== '') {
                    $links[] = '<a href="' . e(productUrl($next)) . '">' . e(__('detail_next_product')) . '：'
                        . e((string) $next['title']) . '</a>';
                }
                if ($links === []) return '';
                $data['html'] = '<nav class="yk-product-prev-next">' . implode('', $links) . '</nav>';
                break;

            case 'related':
                $related = is_array($context['related'] ?? null) ? $context['related'] : [];
                $items = [];
                foreach ($related as $row) {
                    if (!is_array($row)) continue;
                    $label = trim((string) ($row['title'] ?? ''));
                    if ($label === '') continue;
                    $items[] = '<li><a href="' . e(productUrl($row)) . '">' . e($label) . '</a></li>';
                }
                if ($items === []) return '';
                $data['html'] = '<div class="yk-product-related"><h2>' . e(__('detail_related_products'))
                    . '</h2><ul>' . implode('', $items) . '</ul></div>';
                break;

            case 'title':
                $data['text'] = (string) ($product['title'] ?? '');
                $data['level'] ??= 'h1';
                break;
            case 'image':
                $data['src'] = (string) ($product['cover'] ?? '');
                $data['alt'] = (string) ($product['title'] ?? '');
                break;
            case 'content':
                $data['html'] = function_exists('sanitizeHtml') ? sanitizeHtml((string) ($product['content'] ?? '')) : '';
                break;
            case 'button':
                $data['text'] ??= __('blox_product_link_label');
                $data['url'] = productPrettyUrl($product);
                break;
        }
        // 派生业务字段的标记是引擎自己拼的（每个值都过 e()），不是用户富文本：
        // 不能走 TextElement 的 sanitizeHtml——净化会把 data-yk-gallery-* 这类交互属性
        // 连同灯箱锚点一起剥掉，相册就点不开了。内容字段仍走 delegate 保持既有净化。
        if (in_array($this->field, ['gallery', 'specs', 'prev-next', 'related', 'highlights'], true)) {
            return $this->textShell($data, (string) ($data['html'] ?? ''));
        }
        return $this->delegate()->render($data);
    }

    /**
     * 大图 + 缩略图条：每张大图都是灯箱锚点，只显示当前一张（其余 hidden，懒加载的不会提前下载）；
     * 缩略图按钮切换显示哪张。灯箱仍按全部锚点的顺序浏览，脚本缺失时停在第一张、照样能点开原图。
     * @param list<string> $images
     */
    private function galleryWithThumbs(array $images, string $title, array $data = []): string
    {
        $frame = self::galleryFrame($data, 'object-contain');
        $main = $thumbs = '';
        foreach ($images as $i => $image) {
            $label = __('blox_product_gallery_show', ['n' => (string) ($i + 1), 'total' => (string) count($images)]);
            $main .= '<a href="' . e($image) . '" data-yk-gallery-item data-yk-gallery-full="' . e($image) . '"'
                . ' data-yk-gallery-alt="' . e($title) . '" aria-label="' . e(__('blox_product_gallery_zoom')) . '"'
                . ($i > 0 ? ' hidden' : '')
                . $frame['anchor']
                . '<img alt="' . e($title) . '" decoding="async" ' . ($i === 0 ? 'fetchpriority="high" ' : 'loading="lazy" ')
                . responsiveImageAttributes($image, 'medium', '(min-width: 1024px) 40vw, 100vw')
                . $frame['img'] . '></a>';
            $thumbs .= '<button type="button" data-yk-gallery-thumb="' . $i . '" aria-label="' . e($label) . '"'
                . ($i === 0 ? ' aria-current="true"' : '')
                . ' class="shrink-0 w-16 h-16 overflow-hidden rounded-md border-2 bg-gray-100 '
                . ($i === 0 ? 'border-primary' : 'border-transparent') . '">'
                . '<img alt="" loading="lazy" decoding="async" ' . responsiveImageAttributes($image, 'thumb', '64px')
                . ' class="w-full h-full object-cover"></button>';
        }
        return '<div class="yk-product-gallery" data-yk-gallery data-yk-gallery-layout="thumbs">' . $main
            . '<div class="mt-3 flex gap-2 overflow-x-auto" data-yk-gallery-thumbs>' . $thumbs . '</div></div>';
    }

    /**
     * 相册大图的显示框属性（锚点 class/style 与 img class/style）。跟随排版时与升级前逐字节一致：
     * 方形框，网格裁切铺满、大图+缩略图完整显示。锚点 href 仍是原图，灯箱放大看的是原图。
     *
     * @return array{anchor:string,img:string}
     */
    private static function galleryFrame(array $data, string $followFit): array
    {
        $f = BloxImageFraming::productFrame($data, 'aspect-square', $followFit);
        $anchorClass = trim('block ' . $f['frameClass'] . ' overflow-hidden rounded-lg bg-gray-100');
        $anchor = ' class="' . e($anchorClass) . '"' . ($f['frameStyle'] !== '' ? ' style="' . e($f['frameStyle']) . '"' : '') . '>';
        $img = ' class="w-full ' . e($f['imgClass']) . '"' . ($f['imgStyle'] !== '' ? ' style="' . e($f['imgStyle']) . '"' : '');
        return ['anchor' => $anchor, 'img' => $img];
    }

    /** 与 TextElement 同款外观壳（prose + 圆角 + 颜色 + 动画），区别是不做富文本净化。 */
    private function textShell(array $data, string $html): string
    {
        $radiusKey = is_string($data['radius'] ?? null) ? $data['radius'] : 'none';
        $radius = ['none' => '', 'md' => ' rounded-lg', 'xl' => ' rounded-2xl'][$radiusKey] ?? '';
        $color = self::cssColor($data['color'] ?? null);
        $style = $color !== null ? ' style="color:' . htmlspecialchars($color, ENT_QUOTES) . ';"' : '';

        if (function_exists('codeBlockSeen')) {
            codeBlockSeen($html);   // 页尾代码复制脚本只在出过代码块的页面输出
        }
        return '<div class="prose prose-lg max-w-none' . $radius . '"' . $style
            . $this->animationAttrs($data) . '>' . $html . '</div>';
    }

    /**
     * 相册灯箱依赖：站点既有 PhotoSwipe 资源 + 绑定脚本。
     *
     * 走 BloxAssetCollector（元素声明 → 页面按实际渲染节点去重输出），
     * 不在这里手写灯箱：放大/滑动/键盘/关闭动画都是 PhotoSwipe 的行为，
     * 与原生 product.php 共用同一批本地资源（无 CDN）。
     *
     * @return list<string>
     */
    public function scripts(): array
    {
        if ($this->field !== 'gallery') return [];
        return [
            '/assets/photoswipe/photoswipe.umd.min.js',
            '/assets/photoswipe/photoswipe-lightbox.umd.min.js',
            '/assets/js/yikay-product-gallery.js',
        ];
    }

    /** @return list<string> */
    public function styles(): array
    {
        return $this->field === 'gallery' ? ['/assets/photoswipe/photoswipe.css'] : [];
    }
}
