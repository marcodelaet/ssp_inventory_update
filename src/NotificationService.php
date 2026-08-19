<?php

namespace App;

class NotificationService
{
    private array $config;

    public function __construct(?array $config = null)
    {
        $appConfig = require __DIR__ . '/../config/app.php';
        $base = $appConfig['auth']['notifications'] ?? [];
        $this->config = array_replace_recursive($base, $config ?? []);
    }

    public function sendPasswordReset(string $channel, string $recipient, string $password, string $username): bool
    {
        $subject = 'Nova senha — SSP Inventory';
        $message = "Olá, {$username}.\n\n"
            . "Sua nova senha temporária é: {$password}\n"
            . "Altere-a após o primeiro acesso.\n\n"
            . 'Se você não solicitou esta alteração, contate o administrador imediatamente.';

        return $this->send($channel, $recipient, $subject, $message, 'password_reset');
    }

    public function sendTwoFactorCode(string $channel, string $recipient, string $code, string $username): bool
    {
        $subject = 'Código de verificação — SSP Inventory';
        $message = "Olá, {$username}.\n\nSeu código de verificação é: {$code}\nValidade: 5 minutos.\n\nNão compartilhe este código.";

        return $this->send($channel, $recipient, $subject, $message, 'two_factor');
    }

    public function sendNewUserCredentials(string $channel, string $recipient, string $username, string $password): bool
    {
        $subject = 'Acesso ao SSP Inventory';
        $message = "Olá.\n\nSeu usuário foi criado.\nUsuário: {$username}\nSenha temporária: {$password}\n\nAltere a senha no primeiro acesso.";

        return $this->send($channel, $recipient, $subject, $message, 'new_user');
    }

    private function send(string $channel, string $recipient, string $subject, string $message, string $messageType = 'generic'): bool
    {
        $driver = $this->resolveDriver();

        return match ($channel) {
            'email' => $this->sendEmail($recipient, $subject, $message, $driver),
            'sms', 'whatsapp' => $this->sendSmsLike($channel, $recipient, $message, $driver, $messageType),
            default => throw new \InvalidArgumentException("Canal de envio inválido: {$channel}"),
        };
    }

    private function resolveDriver(): string
    {
        return strtolower(trim((string) ($this->config['driver'] ?? 'log')));
    }

    public function diagnostics(): array
    {
        $twilio = $this->config['twilio'] ?? [];

        return [
            'driver' => $this->resolveDriver(),
            'email_driver' => $this->resolveEmailDriver($this->resolveDriver()),
            'twilio_trial_mode' => $this->isTwilioTrialMode(),
            'curl' => function_exists('curl_init'),
            'allow_url_fopen' => filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOL),
            'twilio_account_sid' => trim((string) ($twilio['account_sid'] ?? '')) !== '',
            'twilio_auth_token' => trim((string) ($twilio['auth_token'] ?? '')) !== '',
            'twilio_sms_from' => trim((string) ($twilio['sms_from'] ?? '')),
            'twilio_whatsapp_from' => trim((string) ($twilio['whatsapp_from'] ?? '')),
            'twilio_whatsapp_content_sids' => array_keys(array_filter(
                (array) ($twilio['whatsapp_content_sids'] ?? []),
                static fn ($value) => trim((string) $value) !== ''
            )),
            'default_country_code' => (string) ($this->config['default_country_code'] ?? '55'),
        ];
    }

    private function sendEmail(string $email, string $subject, string $body, string $driver): bool
    {
        $emailDriver = $this->resolveEmailDriver($driver);

        if ($emailDriver === 'log') {
            $this->logDelivery('email', $email, 'driver=log', $body);
            return true;
        }

        if ($emailDriver === 'smtp') {
            return $this->sendViaSmtp($email, $subject, $body);
        }

        throw new \RuntimeException("Driver de e-mail não suportado: {$emailDriver}");
    }

    private function resolveEmailDriver(string $driver): string
    {
        if (in_array($driver, ['log', 'smtp'], true)) {
            return $driver;
        }

        $configured = strtolower(trim((string) ($this->config['email_driver'] ?? 'smtp')));
        if (in_array($configured, ['log', 'smtp'], true)) {
            return $configured;
        }

        return 'smtp';
    }

    private function sendSmsLike(string $channel, string $phone, string $body, string $driver, string $messageType): bool
    {
        $normalizedPhone = $this->formatPhoneE164($phone);
        if ($normalizedPhone === null) {
            throw new \InvalidArgumentException('Telefone inválido para envio.');
        }

        if ($driver === 'log') {
            $this->logDelivery($channel, $normalizedPhone, 'driver=log', $body);
            return true;
        }

        if ($driver === 'twilio') {
            return $this->sendViaTwilio($channel, $normalizedPhone, $body, $messageType);
        }

        throw new \RuntimeException("Driver de notificação não suportado: {$driver}");
    }

    private function sendViaSmtp(string $to, string $subject, string $body): bool
    {
        $smtp = $this->config['smtp'] ?? [];
        $from = $smtp['from'] ?? 'noreply@localhost';
        $headers = [
            'MIME-Version: 1.0',
            'Content-type: text/plain; charset=UTF-8',
            'From: ' . $from,
            'X-Mailer: SSP-Inventory',
        ];

        return @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, implode("\r\n", $headers));
    }

    private function sendViaTwilio(string $channel, string $phoneE164, string $body, string $messageType): bool
    {
        $twilio = $this->config['twilio'] ?? [];
        $sid = trim((string) ($twilio['account_sid'] ?? ''));
        $token = trim((string) ($twilio['auth_token'] ?? ''));
        $rawFrom = $channel === 'whatsapp'
            ? trim((string) ($twilio['whatsapp_from'] ?? ''))
            : trim((string) ($twilio['sms_from'] ?? ''));

        if ($sid === '' || $token === '' || $rawFrom === '') {
            throw new \RuntimeException('Twilio não configurado. Informe account_sid, auth_token e número remetente.');
        }

        $this->assertTwilioCredentials($sid, $token);

        $from = $this->formatTwilioFrom($channel, $rawFrom);
        $to = $this->formatTwilioTo($channel, $phoneE164);
        $payload = $this->buildTwilioPayload($channel, $from, $to, $body, $messageType, $twilio);
        $payloadSummary = $this->summarizeTwilioPayload($payload);

        if ($channel === 'whatsapp' || ($channel === 'sms' && $this->isTwilioTrialMode())) {
            $this->logDelivery($channel, $to, 'twilio:trial_payload', $body);
        }

        $this->logDelivery($channel, $to, 'twilio:request', $payloadSummary);

        $result = $this->twilioCreateMessage($sid, $token, $payload);

        $this->logDelivery(
            $channel,
            $to,
            'twilio:' . ($result['sid'] ?? ''),
            $body . ' | status=' . ($result['status'] ?? 'unknown') . ' | ' . $payloadSummary
        );

        if (($result['status'] ?? '') === 'failed' || ($result['status'] ?? '') === 'undelivered') {
            throw new \RuntimeException('Twilio não entregou a mensagem: ' . ($result['error_message'] ?? 'status ' . $result['status']));
        }

        return !empty($result['sid']);
    }

    private function twilioCreateMessage(string $sid, string $token, array $payload): array
    {
        $url = "https://api.twilio.com/2010-04-01/Accounts/{$sid}/Messages.json";
        $requestPayload = array_filter(
            $payload,
            static fn ($value) => $value !== null && $value !== ''
        );
        $encodedPayload = http_build_query($requestPayload);

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $encodedPayload,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_USERPWD => $sid . ':' . $token,
                CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
            ]);
            $response = curl_exec($ch);
            $statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);

            if ($response === false) {
                throw new \RuntimeException('Falha de conexão com Twilio: ' . $curlError);
            }

            $json = json_decode($response, true) ?? [];
            if ($statusCode >= 400) {
                $this->logTwilioError(
                    (string) ($payload['To'] ?? ''),
                    (string) ($payload['From'] ?? ''),
                    $json,
                    $response
                );
                throw new \RuntimeException($this->formatTwilioError($json, $statusCode));
            }

            return $json;
        }

        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => [
                    'Authorization: Basic ' . base64_encode($sid . ':' . $token),
                    'Content-Type: application/x-www-form-urlencoded',
                ],
                'content' => $encodedPayload,
                'timeout' => 20,
                'ignore_errors' => true,
            ],
        ]);

        $response = @file_get_contents($url, false, $context);
        if ($response === false) {
            throw new \RuntimeException('Falha ao conectar na API Twilio.');
        }

        $json = json_decode($response, true) ?? [];
        if (isset($json['code']) || isset($json['error_code'])) {
            $this->logTwilioError(
                (string) ($payload['To'] ?? ''),
                (string) ($payload['From'] ?? ''),
                $json,
                $response
            );
            throw new \RuntimeException($this->formatTwilioError($json, 400));
        }

        return $json;
    }

    private function buildTwilioPayload(
        string $channel,
        string $from,
        string $to,
        string $body,
        string $messageType,
        array $twilio
    ): array {
        $payload = [
            'To' => $to,
            'From' => $from,
        ];

        $messagingServiceSid = trim((string) ($twilio['messaging_service_sid'] ?? ''));
        if ($messagingServiceSid !== '') {
            $payload['MessagingServiceSid'] = $messagingServiceSid;
        }

        if ($channel === 'whatsapp') {
            $content = $this->resolveWhatsAppContent($messageType, $body, $twilio);
            if ($content === null) {
                throw new \RuntimeException(
                    'WhatsApp requer ContentSid (template). Configure twilio.whatsapp_content_sids '
                    . 'em config/auth.local.php. Copie o HX... em Console Twilio → Messaging → Try out WhatsApp.'
                );
            }

            $payload['ContentSid'] = $content['ContentSid'];
            if (!empty($content['ContentVariables'])) {
                $payload['ContentVariables'] = $content['ContentVariables'];
            }

            return $payload;
        }

        $payload['Body'] = $this->resolveTrialSmsTemplateBody($body, $messageType);

        return $payload;
    }

    private function summarizeTwilioPayload(array $payload): string
    {
        $parts = [
            'from=' . ($payload['From'] ?? ''),
        ];

        if (!empty($payload['ContentSid'])) {
            $parts[] = 'contentSid=' . $payload['ContentSid'];
        }

        if (!empty($payload['ContentVariables'])) {
            $parts[] = 'contentVariables=' . $payload['ContentVariables'];
        }

        if (!empty($payload['Body'])) {
            $parts[] = 'body=' . $payload['Body'];
        }

        return implode(' ', $parts);
    }

    private function resolveWhatsAppContent(string $messageType, string $body, array $twilio): ?array
    {
        $contentSid = $this->resolveWhatsAppContentSid($messageType, $twilio);
        if ($contentSid === null) {
            return null;
        }

        $variables = $this->resolveWhatsAppContentVariables($messageType, $body, $twilio);

        return [
            'ContentSid' => $contentSid,
            'ContentVariables' => $variables !== [] ? json_encode($variables, JSON_UNESCAPED_UNICODE) : null,
        ];
    }

    private function resolveWhatsAppContentSid(string $messageType, array $twilio): ?string
    {
        $contentSids = $twilio['whatsapp_content_sids'] ?? [];
        $candidates = [
            $contentSids[$messageType] ?? null,
            $contentSids['generic'] ?? null,
            $twilio['whatsapp_content_sid'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            $contentSid = strtoupper(trim((string) $candidate));
            if ($contentSid !== '' && str_starts_with($contentSid, 'HX') && strlen($contentSid) === 34) {
                return $contentSid;
            }
        }

        return null;
    }

    private function resolveWhatsAppContentVariables(string $messageType, string $body, array $twilio): array
    {
        $configured = $twilio['whatsapp_content_variables'][$messageType] ?? null;
        if (is_array($configured) && $configured !== []) {
            return $this->hydrateConfiguredContentVariables($configured, $body);
        }

        return match ($messageType) {
            'two_factor' => $this->extractContentVariable($body, '/\b(\d{6})\b/'),
            'password_reset', 'new_user' => $this->extractContentVariable($body, '/senha tempor[aá]ria(?:\s+[ée])?:?\s*(\S+)/iu'),
            default => [],
        };
    }

    private function hydrateConfiguredContentVariables(array $configured, string $body): array
    {
        $variables = [];

        foreach ($configured as $key => $value) {
            if (!is_string($value)) {
                continue;
            }

            $variables[(string) $key] = match ($value) {
                '{{code}}' => $this->firstCapture($body, '/\b(\d{6})\b/'),
                '{{password}}' => $this->firstCapture($body, '/senha tempor[aá]ria(?:\s+[ée])?:?\s*(\S+)/iu'),
                '{{username}}' => $this->firstCapture($body, '/usu[aá]rio(?:\s+foi\s+criado\.)?\s*[\r\n]*usu[aá]rio:\s*(\S+)/iu')
                    ?: $this->firstCapture($body, '/Ol[aá],\s*(\S+)/iu'),
                '{{body}}' => trim($body),
                default => $value,
            };
        }

        return array_filter(
            $variables,
            static fn ($value) => $value !== null && $value !== ''
        );
    }

    private function extractContentVariable(string $body, string $pattern): array
    {
        $value = $this->firstCapture($body, $pattern);

        return $value === null ? [] : ['1' => $value];
    }

    private function firstCapture(string $body, string $pattern): ?string
    {
        if (!preg_match($pattern, $body, $matches)) {
            return null;
        }

        return trim((string) ($matches[1] ?? ''));
    }

    private function formatTwilioFrom(string $channel, string $from): string
    {
        if ($channel !== 'whatsapp') {
            return str_starts_with($from, '+') ? $from : '+' . ltrim($from, '+');
        }

        if (str_starts_with(strtolower($from), 'whatsapp:')) {
            return $from;
        }

        $number = str_starts_with($from, '+') ? $from : '+' . ltrim($from, '+');

        return 'whatsapp:' . $number;
    }

    private function formatTwilioTo(string $channel, string $phoneE164): string
    {
        if ($channel !== 'whatsapp') {
            return $phoneE164;
        }

        return str_starts_with(strtolower($phoneE164), 'whatsapp:')
            ? $phoneE164
            : 'whatsapp:' . $phoneE164;
    }

    private function formatPhoneE164(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone) ?? '';
        if ($digits === '') {
            return null;
        }

        $defaultCountry = preg_replace('/\D+/', '', (string) ($this->config['default_country_code'] ?? '55')) ?: '55';

        if (str_starts_with($digits, $defaultCountry) && strlen($digits) >= strlen($defaultCountry) + 10) {
            return '+' . $digits;
        }

        if (str_starts_with($digits, '1') && strlen($digits) === 11) {
            return '+' . $digits;
        }

        if (strlen($digits) === 10 || strlen($digits) === 11) {
            return '+' . $defaultCountry . $digits;
        }

        return '+' . $digits;
    }

    private function formatTwilioError(array $json, int $statusCode): string
    {
        $message = trim((string) ($json['message'] ?? 'Erro desconhecido'));
        $code = (int) ($json['code'] ?? $json['error_code'] ?? $statusCode);

        if ($code === 20003) {
            return 'Twilio (20003): autenticação falhou. Verifique account_sid e auth_token em config/auth.local.php '
                . '(Console Twilio → Account → API keys & tokens). Se regenerou o token, atualize o arquivo.';
        }

        if ($code === 572006) {
            return 'Twilio (572006): conta trial só aceita templates SMS pré-definidos. '
                . 'Ative twilio_trial_mode em config/auth.local.php ou faça upgrade da conta Twilio '
                . 'para enviar senhas/códigos personalizados.';
        }

        if ($code === 21654) {
            return 'Twilio (21654): WhatsApp exige ContentSid (template). Configure twilio.whatsapp_content_sids '
                . 'em config/auth.local.php com o HX... copiado do Console → Messaging → Try out WhatsApp.';
        }

        return "Twilio ({$code}): {$message}";
    }

    private function isTwilioTrialMode(): bool
    {
        return filter_var($this->config['twilio_trial_mode'] ?? false, FILTER_VALIDATE_BOOL);
    }

    private function resolveTrialSmsTemplateBody(string $body, string $messageType): string
    {
        if (!$this->isTwilioTrialMode()) {
            return $body;
        }

        return $this->resolveTrialSmsTemplate($messageType);
    }

    private function resolveTrialSmsTemplate(string $messageType): string
    {
        return match ($messageType) {
            'two_factor' => 'sms_2fa',
            'password_reset' => 'sms_account_alerts',
            'new_user' => 'sms_internal_alerts',
            default => 'sms_customer_support',
        };
    }

    private function assertTwilioCredentials(string $sid, string $token): void
    {
        if (!str_starts_with($sid, 'AC') || strlen($sid) !== 34) {
            throw new \RuntimeException('Account SID inválido. Deve começar com AC e ter 34 caracteres.');
        }

        if (strlen($token) !== 32) {
            throw new \RuntimeException('Auth Token inválido. Deve ter 32 caracteres (copie o Primary Auth Token no console Twilio).');
        }
    }

    private function logTwilioError(string $to, string $from, array $json, string $rawResponse): void
    {
        $logDir = __DIR__ . '/../storage/logs';
        if (!is_dir($logDir)) {
            mkdir($logDir, 0755, true);
        }

        $line = sprintf(
            "[%s] twilio_error to=%s from=%s code=%s message=%s response=%s\n",
            date('c'),
            $to,
            $from,
            (string) ($json['code'] ?? $json['error_code'] ?? ''),
            (string) ($json['message'] ?? ''),
            str_replace(["\r", "\n"], ' ', $rawResponse)
        );

        file_put_contents($logDir . '/notifications.log', $line, FILE_APPEND | LOCK_EX);
    }

    private function logDelivery(string $channel, string $recipient, string $subject, string $body): void
    {
        $logDir = __DIR__ . '/../storage/logs';
        if (!is_dir($logDir)) {
            mkdir($logDir, 0755, true);
        }

        $line = sprintf(
            "[%s] channel=%s recipient=%s subject=%s body=%s\n",
            date('c'),
            $channel,
            $recipient,
            $subject,
            str_replace(["\r", "\n"], ' ', $body)
        );

        file_put_contents($logDir . '/notifications.log', $line, FILE_APPEND | LOCK_EX);
    }
}
