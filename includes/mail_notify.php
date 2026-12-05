<?php
/**
 * Yikai CMS - 邮件通知
 *
 * 基于后台可编辑的邮件模板发送通知，支持 {{变量}} 替换
 */

declare(strict_types=1);

/**
 * 渲染邮件模板（替换变量）
 */
function renderMailTemplate(string $template, array $vars): string
{
    // 公共变量
    $vars['site_name'] = $vars['site_name'] ?? configRawLang('site_name', 'Yikai CMS');
    $vars['site_url']  = $vars['site_url'] ?? siteBaseUrl();
    $vars['date']      = $vars['date'] ?? date('Y-m-d H:i:s');

    foreach ($vars as $key => $value) {
        $template = str_replace('{{' . $key . '}}', (string)$value, $template);
    }
    return $template;
}

/**
 * 发送模板邮件
 *
 * @param string $to         收件人
 * @param string $tplPrefix  模板前缀，如 'inquiry' 对应 mail_tpl_inquiry_subject / mail_tpl_inquiry_body
 * @param array  $vars       模板变量
 */
function sendTemplateMail(string $to, string $tplPrefix, array $vars): bool
{
    return sendTemplateMailResult($to, $tplPrefix, $vars)['status'] === 'sent';
}

/**
 * 发送模板邮件并说明结果（2.4.0：询盘据此记下通知邮件的去向）。
 * status：sent / failed（log_id 指向 mail_log 那一行，0 = 日志没写成）；
 *         no_template（模板为空）、cancelled（插件过滤器取消或改由插件自己发送）——这两种没有日志行。
 *
 * @return array{status:string,log_id:int}
 */
function sendTemplateMailResult(string $to, string $tplPrefix, array $vars): array
{
    $subjectTpl = config("mail_tpl_{$tplPrefix}_subject");
    $bodyTpl    = config("mail_tpl_{$tplPrefix}_body");

    if (empty($subjectTpl) || empty($bodyTpl)) return ['status' => 'no_template', 'log_id' => 0];

    $subject = renderMailTemplate($subjectTpl, $vars);
    $body    = renderMailTemplate($bodyTpl, $vars);
    // 阿拉伯语等从右到左的站点：邮件客户端默认按从左到右排版，正文整体包一层方向
    if (function_exists('siteLang') && class_exists('LanguageRegistry') && LanguageRegistry::isRtl(siteLang())) {
        $body = '<div dir="rtl" style="direction:rtl;text-align:right">' . $body . '</div>';
    }

    // 过滤器：允许插件修改邮件内容/收件人
    $mail = apply_filters('mail_notify', [
        'to'      => $to,
        'subject' => $subject,
        'body'    => $body,
        'tpl'     => $tplPrefix,
        'vars'    => $vars,
    ]);

    if (empty($mail) || empty($mail['to'])) return ['status' => 'cancelled', 'log_id' => 0];

    if (class_exists('MailDelivery')) MailDelivery::forgetLastRecordedId();
    try {
        $result = sendMail($mail['to'], $mail['subject'], $mail['body']);
    } catch (\Throwable $e) {
        $result = false;
    }
    return [
        'status' => $result === true ? 'sent' : 'failed',
        'log_id' => class_exists('MailDelivery') ? MailDelivery::lastRecordedId() : 0,
    ];
}

/**
 * 新询盘邮件通知（发给管理员）。返回结果供询盘记录挂上（InquiryAttribution::linkNotification）：
 * off（后台没开询盘通知）、no_recipient（没填通知邮箱），其余见 sendTemplateMailResult()。
 *
 * @return array{status:string,log_id:int}
 */
function notifyNewInquiry(array $data): array
{
    if (config('mail_notify_form') !== '1') return ['status' => 'off', 'log_id' => 0];

    $adminEmail = config('mail_admin');
    if (empty($adminEmail)) return ['status' => 'no_recipient', 'log_id' => 0];

    return sendTemplateMailResult($adminEmail, 'inquiry', [
        'product_title' => $data['product_title'] ?? '',
        'name'          => $data['name'] ?? '-',
        'phone'         => $data['phone'] ?? '-',
        'email'         => $data['email'] ?? '',
        'company'       => $data['company'] ?? '',
        'content'       => $data['content'] ?? '',
        'ip'            => $data['ip'] ?? '-',
    ]);
}

/**
 * 会员注册确认邮件（发给用户）
 */
function notifyUserRegister(string $email, string $username): void
{
    sendTemplateMail($email, 'register', [
        'username' => $username,
        'email'    => $email,
    ]);
}

/**
 * 找回密码邮件（发给用户）
 */
function notifyForgotPassword(string $email, string $username, string $resetLink): void
{
    sendTemplateMail($email, 'forgot', [
        'username'   => $username,
        'email'      => $email,
        'reset_link' => $resetLink,
    ]);
}

/**
 * 密码已重置通知（发给用户）
 */
function notifyPasswordReset(string $email, string $username): void
{
    sendTemplateMail($email, 'reset', [
        'username' => $username,
        'email'    => $email,
    ]);
}
