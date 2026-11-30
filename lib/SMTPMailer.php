<?php

class SMTPMailer
{
    private string $host;
    private int $port;
    private string $encryption;
    private string $username;
    private string $password;
    private string $fromEmail;
    private string $fromName;
    private int $timeout;
    private array $logs = [];

    public function __construct(array $config = [])
    {
        $defaults = self::loadConfig();
        $merged = array_merge($defaults, $config);

        $this->host = $merged['host'] ?? 'smtp.gmail.com';
        $this->port = (int)($merged['port'] ?? 587);
        $this->encryption = strtolower($merged['encryption'] ?? 'tls');
        $this->username = trim($merged['username'] ?? '');
        $this->password = trim($merged['password'] ?? '');
        $this->fromEmail = trim($merged['from_email'] ?? ($this->username ?: 'noreply@tshs.edu.ph'));
        $this->fromName = trim($merged['from_name'] ?? 'TSHS Work Immersion Portal');
        $this->timeout = (int)($merged['timeout'] ?? 15);
    }

    public static function loadConfig(): array
    {
        $configFile = __DIR__ . '/../config/mail.php';
        $jsonFile = __DIR__ . '/../config/mail.json';

        $config = [
            'host' => 'smtp.gmail.com',
            'port' => 587,
            'encryption' => 'tls',
            'username' => '',
            'password' => '',
            'from_email' => 'noreply@tshs.edu.ph',
            'from_name' => 'TSHS Work Immersion Portal',
            'timeout' => 15
        ];

        if (file_exists($configFile)) {
            $loaded = require $configFile;
            if (is_array($loaded)) {
                $config = array_merge($config, $loaded);
            }
        }

        if (file_exists($jsonFile)) {
            $jsonContent = @file_get_contents($jsonFile);
            if ($jsonContent) {
                $loadedJson = json_decode($jsonContent, true);
                if (is_array($loadedJson)) {
                    $config = array_merge($config, $loadedJson);
                }
            }
        }

        return $config;
    }

    public static function saveConfig(array $newConfig): bool
    {
        $jsonFile = __DIR__ . '/../config/mail.json';
        $existing = self::loadConfig();
        $merged = array_merge($existing, $newConfig);
        return (bool)@file_put_contents($jsonFile, json_encode($merged, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    public function getLogs(): array
    {
        return $this->logs;
    }

    private function log(string $msg): void
    {
        $this->logs[] = '[' . date('Y-m-d H:i:s') . '] ' . $msg;
    }

    public function send(string $toEmail, string $subject, string $htmlBody, string $textBody = ''): array
    {
        $this->logs = [];
        $toEmail = trim($toEmail);

        if (empty($toEmail) || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'error' => 'Invalid recipient email address.', 'logs' => $this->logs];
        }

        if (empty($this->username) || empty($this->password)) {
            
            $this->log('No SMTP username/password configured. Attempting PHP mail() fallback.');
            $headers = [
                'MIME-Version: 1.0',
                'Content-type: text/html; charset=UTF-8',
                'From: ' . $this->fromName . ' <' . $this->fromEmail . '>',
                'Reply-To: ' . $this->fromEmail,
                'X-Mailer: PHP/' . phpversion()
            ];
            $mailSent = @mail($toEmail, $subject, $htmlBody, implode("\r\n", $headers));
            return [
                'success' => $mailSent,
                'method' => 'php_mail',
                'warning' => 'SMTP credentials not configured in api/config/mail.json. Configured sender email: ' . $this->fromEmail,
                'logs' => $this->logs
            ];
        }

        // Resolve IPv4 upfront so stream_socket_client does not double-wait on IPv6 + IPv4 timeouts
        $resolvedHost = filter_var($this->host, FILTER_VALIDATE_IP) ? $this->host : (gethostbyname($this->host) ?: $this->host);
        $socketHost = ($this->encryption === 'ssl' ? 'ssl://' : '') . $resolvedHost;
        $connectTimeout = max(2, min($this->timeout, 5));
        $context = stream_context_create([
            'ssl' => [
                'peer_name' => $this->host,
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true
            ]
        ]);

        $this->log("Connecting to {$socketHost}:{$this->port} ({$this->host})...");
        $socket = @stream_socket_client(
            "{$socketHost}:{$this->port}",
            $errno,
            $errstr,
            $connectTimeout,
            STREAM_CLIENT_CONNECT,
            $context
        );

        if (!$socket) {
            $this->log("Connection failed: {$errstr} ({$errno})");
            return ['success' => false, 'error' => "SMTP Connection failed: {$errstr}", 'logs' => $this->logs];
        }

        stream_set_timeout($socket, $this->timeout);

        try {
            $res = $this->readResponse($socket);
            if (substr($res, 0, 3) !== '220') {
                throw new Exception("Unexpected server greeting: {$res}");
            }

            $this->sendCommand($socket, "EHLO " . (gethostname() ?: 'localhost'));
            $res = $this->readResponse($socket);

            if ($this->encryption === 'tls' || $this->port === 587) {
                $this->sendCommand($socket, "STARTTLS");
                $res = $this->readResponse($socket);
                if (substr($res, 0, 3) !== '220') {
                    throw new Exception("STARTTLS failed: {$res}");
                }

                $crypto = @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT);
                if (!$crypto) {
                    throw new Exception("TLS negotiation failed.");
                }

                $this->sendCommand($socket, "EHLO " . (gethostname() ?: 'localhost'));
                $res = $this->readResponse($socket);
            }

            $this->sendCommand($socket, "AUTH LOGIN");
            $res = $this->readResponse($socket);
            if (substr($res, 0, 3) !== '334') {
                throw new Exception("AUTH LOGIN rejected: {$res}");
            }

            $this->sendCommand($socket, base64_encode($this->username));
            $res = $this->readResponse($socket);
            if (substr($res, 0, 3) !== '334') {
                throw new Exception("Username rejected: {$res}");
            }

            $cleanPass = str_replace(' ', '', $this->password);
            $this->sendCommand($socket, base64_encode($cleanPass));
            $res = $this->readResponse($socket);
            if (substr($res, 0, 3) !== '235') {
                throw new Exception("Authentication failed (check Google App Password): {$res}");
            }

            $this->log("SMTP Authentication successful for {$this->username}");

            $from = $this->fromEmail ?: $this->username;
            $this->sendCommand($socket, "MAIL FROM:<{$from}>");
            $res = $this->readResponse($socket);
            if (substr($res, 0, 3) !== '250') {
                throw new Exception("MAIL FROM rejected: {$res}");
            }

            $this->sendCommand($socket, "RCPT TO:<{$toEmail}>");
            $res = $this->readResponse($socket);
            if (substr($res, 0, 3) !== '250' && substr($res, 0, 3) !== '251') {
                throw new Exception("RCPT TO rejected for {$toEmail}: {$res}");
            }

            $this->sendCommand($socket, "DATA");
            $res = $this->readResponse($socket);
            if (substr($res, 0, 3) !== '354') {
                throw new Exception("DATA command rejected: {$res}");
            }

            $boundary = "----=_Part_" . md5(uniqid((string)mt_rand(), true));
            $headers = [];
            $headers[] = "From: =?UTF-8?B?" . base64_encode($this->fromName) . "?= <{$from}>";
            $headers[] = "To: <{$toEmail}>";
            $headers[] = "Subject: =?UTF-8?B?" . base64_encode($subject) . "?=";
            $headers[] = "Date: " . date('r');
            $headers[] = "Message-ID: <" . md5(uniqid((string)mt_rand(), true)) . "@" . ($this->host) . ">";
            $headers[] = "MIME-Version: 1.0";
            $headers[] = "Content-Type: multipart/alternative; boundary=\"{$boundary}\"";
            $headers[] = "X-Mailer: TSHS-Portal-LiveMailer/1.0";

            $plain = $textBody ?: strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>', '</div>'], "\n", $htmlBody));

            $body = implode("\r\n", $headers) . "\r\n\r\n";
            $body .= "--{$boundary}\r\n";
            $body .= "Content-Type: text/plain; charset=UTF-8\r\n";
            $body .= "Content-Transfer-Encoding: base64\r\n\r\n";
            $body .= chunk_split(base64_encode($plain)) . "\r\n";

            $body .= "--{$boundary}\r\n";
            $body .= "Content-Type: text/html; charset=UTF-8\r\n";
            $body .= "Content-Transfer-Encoding: base64\r\n\r\n";
            $body .= chunk_split(base64_encode($htmlBody)) . "\r\n";

            $body .= "--{$boundary}--\r\n";
            $body .= "\r\n.";

            $this->sendCommand($socket, $body);
            $res = $this->readResponse($socket);
            if (substr($res, 0, 3) !== '250') {
                throw new Exception("Message data delivery rejected: {$res}");
            }

            $this->sendCommand($socket, "QUIT");
            @fclose($socket);

            $this->log("Email successfully dispatched to {$toEmail} via live Gmail SMTP!");
            return [
                'success' => true,
                'method' => 'live_smtp',
                'recipient' => $toEmail,
                'logs' => $this->logs
            ];
        } catch (Exception $e) {
            $this->log("Error during SMTP transaction: " . $e->getMessage());
            @fclose($socket);
            return [
                'success' => false,
                'error' => $e->getMessage(),
                'logs' => $this->logs
            ];
        }
    }

    private function sendCommand($socket, string $cmd): void
    {
        if (!str_contains($cmd, "\r\n.")) {
            $this->log("> " . (str_starts_with($cmd, 'AUTH') || strlen($cmd) > 60 ? substr($cmd, 0, 10) . '***' : $cmd));
        }
        fwrite($socket, $cmd . "\r\n");
    }

    private function readResponse($socket): string
    {
        $response = '';
        while (($line = fgets($socket, 512)) !== false) {
            $response .= $line;
            if (isset($line[3]) && $line[3] === ' ') {
                break;
            }
        }
        $this->log("< " . trim($response));
        return trim($response);
    }
}
