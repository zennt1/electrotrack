<?php
declare(strict_types=1);

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

function send_electrotrack_email(string $recipient, string $subject, string $html, string $plainText = ''): bool {
    $autoload = __DIR__ . '/../vendor/autoload.php';
    $configFile = __DIR__ . '/../config/mail.php';
    if (!is_file($autoload) || !is_file($configFile)) {
        error_log('ElectroTrack mail setup incomplete: install Composer dependencies and create config/mail.php.');
        return false;
    }
    require_once $autoload;
    $config = require $configFile;
    foreach (['host','username','password','port','encryption','from_email','from_name'] as $key) {
        if (empty($config[$key]) || str_contains((string)$config[$key], 'YOUR_')) {
            error_log('ElectroTrack mail configuration is incomplete: ' . $key);
            return false;
        }
    }
    $mail = new PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host = (string)$config['host'];
        $mail->SMTPAuth = true;
        $mail->Username = (string)$config['username'];
        $mail->Password = (string)$config['password'];
        $mail->SMTPSecure = strtolower((string)$config['encryption']) === 'ssl'
            ? PHPMailer::ENCRYPTION_SMTPS : PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = (int)$config['port'];
        $mail->CharSet = 'UTF-8';
        $mail->setFrom((string)$config['from_email'], (string)$config['from_name']);
        $mail->addAddress($recipient);
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body = $html;
        $mail->AltBody = $plainText !== '' ? $plainText : strip_tags($html);
        $mail->send();
        return true;
    } catch (Exception $e) {
        error_log('ElectroTrack mail error: ' . $mail->ErrorInfo);
        return false;
    }
}
