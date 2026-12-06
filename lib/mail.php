<?php
declare(strict_types=1);

/*
 * Outgoing e-mail (Admin → Settings → Mail). With an SMTP host set, mail is sent with the small SMTP
 * client below (plain, STARTTLS or SSL/TLS, optional AUTH LOGIN). Without one, PHP's mail() is used, which on
 * Windows only works when php.ini has SMTP/smtp_port/sendmail_from set.
 */

const MAIL_ENCRYPTIONS = ['none' => 'None', 'starttls' => 'STARTTLS (usually port 587)', 'ssl' => 'SSL/TLS (usually port 465)'];

/** Mail settings: host, port, encryption, username, password, from, from_name. */
function mail_settings(): array
{
    $s = json_decode((string)setting_get('mail', ''), true);
    $s = is_array($s) ? $s : [];
    return [
        'host'       => (string)($s['host'] ?? ''),
        'port'       => (int)($s['port'] ?? 587),
        'encryption' => isset(MAIL_ENCRYPTIONS[$s['encryption'] ?? '']) ? $s['encryption'] : 'starttls',
        'username'   => (string)($s['username'] ?? ''),
        'password'   => (string)($s['password'] ?? ''),
        'from'       => (string)($s['from'] ?? ''),
        'from_name'  => (string)($s['from_name'] ?? ''),
    ];
}

/** Is enough configured to try sending? (A sender address is always needed.) */
function mail_configured(): bool
{
    return filter_var(mail_settings()['from'], FILTER_VALIDATE_EMAIL) !== false;
}

/** RFC 2047 encoded header text (for non-ASCII subjects and names). */
function mail_header_encode(string $s): string
{
    return preg_match('/[^\x20-\x7e]/', $s) ? '=?UTF-8?B?' . base64_encode($s) . '?=' : $s;
}

/**
 * Send a plain-text UTF-8 mail to one address. Returns null on success, or an error message.
 */
function mail_send(string $to, string $subject, string $body): ?string
{
    $s = mail_settings();
    if (!filter_var($s['from'], FILTER_VALIDATE_EMAIL)) {
        return 'No valid sender address is set (Admin → Settings → Mail).';
    }
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return "Invalid recipient address “{$to}”.";
    }
    // no header injection through names or subjects
    $subject = str_replace(["\r", "\n"], ' ', $subject);
    $fromName = str_replace(["\r", "\n", '"'], ' ', $s['from_name'] !== '' ? $s['from_name'] : (string)cfg('app_name'));
    $from = mail_header_encode($fromName) . ' <' . $s['from'] . '>';
    $domain = substr(strrchr($s['from'], '@'), 1);
    $headers = [
        'From: ' . $from,
        'Date: ' . date('r'),
        'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $domain . '>',
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: base64',
        'X-Mailer: PolStock',
    ];
    $encodedBody = rtrim(chunk_split(base64_encode(str_replace(["\r\n", "\r"], "\n", $body))));

    if ($s['host'] === '') {
        $ok = @mail($to, mail_header_encode($subject), $encodedBody, implode("\r\n", $headers), '-f' . $s['from']);
        return $ok ? null : 'PHP mail() failed (' . (error_get_last()['message'] ?? 'no details') . '). Set an SMTP server instead.';
    }

    $message = implode("\r\n", array_merge(['To: ' . $to, 'Subject: ' . mail_header_encode($subject)], $headers))
        . "\r\n\r\n" . $encodedBody . "\r\n";
    try {
        smtp_send($s, $s['from'], $to, $message);
        return null;
    } catch (RuntimeException $e) {
        return $e->getMessage();
    }
}

/** Deliver one message over SMTP. Throws RuntimeException with the server's answer on failure. */
function smtp_send(array $s, string $from, string $to, string $message): void
{
    $timeout = 15;
    $remote = ($s['encryption'] === 'ssl' ? 'ssl://' : 'tcp://') . $s['host'] . ':' . ($s['port'] ?: 25);
    $ctx = stream_context_create(['ssl' => ['peer_name' => $s['host'], 'SNI_enabled' => true]]);
    $fp = @stream_socket_client($remote, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) {
        throw new RuntimeException("Cannot connect to {$s['host']}:{$s['port']}: " . ($errstr ?: "error $errno"));
    }
    stream_set_timeout($fp, $timeout);

    // read a (possibly multi-line) reply and check its code
    $expect = function (array $codes) use ($fp): string {
        $reply = '';
        while (($line = fgets($fp, 1024)) !== false) {
            $reply .= $line;
            if (strlen($line) < 4 || $line[3] !== '-') {
                break;
            }
        }
        if ($reply === '' || !in_array((int)substr($reply, 0, 3), $codes, true)) {
            throw new RuntimeException('SMTP error: ' . (trim($reply) !== '' ? trim($reply) : 'no answer (timeout)'));
        }
        return $reply;
    };
    $cmd = function (string $line, array $codes) use ($fp, $expect): string {
        fwrite($fp, $line . "\r\n");
        return $expect($codes);
    };

    try {
        $expect([220]);
        $helo = preg_replace('/[^A-Za-z0-9.-]/', '', (string)gethostname()) ?: 'localhost';
        $ehlo = $cmd("EHLO $helo", [250]);
        if ($s['encryption'] === 'starttls') {
            if (stripos($ehlo, 'STARTTLS') === false) {
                throw new RuntimeException('The server does not offer STARTTLS; choose another encryption.');
            }
            $cmd('STARTTLS', [220]);
            if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
                throw new RuntimeException('TLS handshake failed (certificate not trusted?).');
            }
            $cmd("EHLO $helo", [250]);
        }
        if ($s['username'] !== '') {
            $cmd('AUTH LOGIN', [334]);
            $cmd(base64_encode($s['username']), [334]);
            $cmd(base64_encode($s['password']), [235]);
        }
        $cmd("MAIL FROM:<$from>", [250]);
        $cmd("RCPT TO:<$to>", [250, 251]);
        $cmd('DATA', [354]);
        // lines starting with a dot are doubled (dot-stuffing)
        fwrite($fp, preg_replace('/^\./m', '..', $message) . ".\r\n");
        $expect([250]);
        fwrite($fp, "QUIT\r\n"); // the mail is accepted; the answer to QUIT doesn't matter
    } finally {
        fclose($fp);
    }
}
