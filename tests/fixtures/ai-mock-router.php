<?php
/**
 * AiService 的模拟上游（php -S 路由脚本，仅测试用）。
 *
 * 每次请求记一行到 AI_MOCK_LOG（路径、鉴权头、请求体），按路径应答：
 *   /fail/...     上游故障：HTTP 500
 *   /strict/...   不支持 JSON 输出：带 response_format 的请求回 400，去掉后正常应答
 *   .../messages  Anthropic 格式
 *
 * 故障注入：AI_MOCK_LOG.control 文件（JSON）按请求序号（日志里第几行，从 1 起）指定应答方式，"*" 表示其余所有请求：
 *   "500"   上游故障
 *   "cut"   收到并处理了请求，但回复只发出一半就断开（客户端拿不到结果、不知道服务商是否已计费）
 *   "same"  翻译请求原样交回原文（模型回复不合格）
 *   "slow:N" 先等 N 秒再正常应答（测试在这段时间里杀掉执行器）
 * 译文词典：AI_MOCK_LOG.dict 文件（JSON，{"目标语言代码": {"原文": "译文"}}）里有的原文按词典回答（规格翻译规则 e2e 用它
 * 模拟服务商改动数字、符号、单位），没有的仍回「Translated <crc32>」；某语言下 "@repair" 里的条目只用于重译轮（术语表 e2e：
 *   模拟模型第一次没用术语、重译时用对）
 *   其余          OpenAI 兼容格式，回复里带上路径和模型，便于核对请求真正到了哪
 */

declare(strict_types=1);

$log = (string) getenv('AI_MOCK_LOG');
$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$body = json_decode((string) file_get_contents('php://input'), true);
$body = is_array($body) ? $body : [];
if ($log !== '') {
    file_put_contents($log, json_encode([
        'path' => $path,
        'auth' => (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ''),
        'x_api_key' => (string) ($_SERVER['HTTP_X_API_KEY'] ?? ''),
        'body' => $body,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
}

header('Content-Type: application/json');
$model = (string) ($body['model'] ?? '');
$control = $log !== '' && is_file($log . '.control') ? json_decode((string) file_get_contents($log . '.control'), true) : null;
$fault = '';
if (is_array($control)) {
    $seq = count(file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []);
    $fault = (string) ($control[(string) $seq] ?? $control['*'] ?? '');
}
if (str_starts_with($fault, 'slow:')) {
    sleep((int) substr($fault, 5));
    $fault = '';
}
if ($fault === '500') {
    http_response_code(500);
    echo json_encode(['error' => ['message' => 'mock upstream down']]);
    return true;
}
if ($fault === 'cut') {
    // 声明的长度比实际发出的长：客户端读到一半连接就关了
    header('Content-Length: 4096');
    echo '{"choices":[{"message":{"content":"';
    flush();
    exit;
}
if (str_starts_with($path, '/fail/')) {
    http_response_code(500);
    echo json_encode(['error' => ['message' => 'mock upstream down']]);
    return true;
}
if (str_starts_with($path, '/strict/') && isset($body['response_format'])) {
    http_response_code(400);
    echo json_encode(['error' => ['message' => 'response_format json_object is not supported by this model']]);
    return true;
}
// 翻译请求（批量翻译 e2e）：按提示里的 Input JSON 逐键回 ASCII 译文；校对轮原样交回 translation
if (str_contains($path, '/translate/')) {
    $messages = is_array($body['messages'] ?? null) ? $body['messages'] : [];
    $prompt = (string) (end($messages)['content'] ?? '');
    $input = json_decode(explode('Input: ', $prompt, 2)[1] ?? '', true);
    $input = is_array($input) ? $input : [];
    if ($fault === 'same') {
        $reply = $input === [] ? $prompt : (isset($input['translation']) && is_array($input['translation']) ? $input['translation'] : $input);
        echo json_encode(['choices' => [['message' => ['content' => is_string($reply) ? $reply : json_encode($reply, JSON_UNESCAPED_UNICODE)]]]], JSON_UNESCAPED_UNICODE);
        return true;
    }
    $dict = is_file($log . '.dict') ? json_decode((string) file_get_contents($log . '.dict'), true) : null;
    $words = [];
    // 目标语言：首轮提示里的「(language code: xx)」；重译轮只在系统提示里写「Target language: …(xx)」
    $system = '';
    foreach ($messages as $message) if (is_array($message) && ($message['role'] ?? '') === 'system') $system = (string) ($message['content'] ?? '');
    $target = preg_match('/\(language code: ([A-Za-z-]+)\)/', $prompt, $m) === 1 ? $m[1]
        : (preg_match('/Target language: [^(]*\(([A-Za-z-]+)\)/', $system, $m) === 1 ? $m[1] : '');
    if (is_array($dict) && $target !== '' && is_array($dict[$target] ?? null)) $words = $dict[$target];
    // 词典里的 "@repair"：重译轮（「Translate every supplied value completely」）按它回答，模拟模型第二次才用对术语
    if (str_starts_with($prompt, 'Translate every supplied value completely') && is_array($words['@repair'] ?? null)) $words = $words['@repair'] + $words;
    $reply = isset($input['translation']) && is_array($input['translation']) ? $input['translation']
        : array_map(static fn (mixed $text): mixed => is_string($text) && trim($text) !== '' ? (string) ($words[$text] ?? 'Translated ' . crc32($text)) : $text, $input);
    echo json_encode(['choices' => [['message' => ['content' => json_encode($reply)]]], 'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 2, 'total_tokens' => 5]]);
    return true;
}
if (str_ends_with($path, '/messages')) {
    echo json_encode(['content' => [['type' => 'text', 'text' => "OK {$path} {$model}"]], 'usage' => ['input_tokens' => 3, 'output_tokens' => 2]]);
    return true;
}
echo json_encode([
    'choices' => [['message' => ['content' => "OK {$path} {$model}"]]],
    'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 2, 'total_tokens' => 5],
]);
return true;
