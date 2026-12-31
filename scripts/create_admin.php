#!/usr/bin/env php
<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

$rootDir = dirname(__DIR__);
$autoload = $rootDir . '/vendor/autoload.php';
if (!is_file($autoload)) {
    fwrite(STDERR, "Error: vendor/autoload.php not found. Run `composer install` first.\n");
    exit(1);
}

require_once $autoload;

$dotenv = Dotenv\Dotenv::createImmutable($rootDir);
$dotenv->safeLoad();

foreach ((array) getenv() as $envKey => $envVal) {
    if (!isset($_ENV[$envKey]) && is_string($envVal)) {
        $_ENV[$envKey] = $envVal;
    }
}

date_default_timezone_set('UTC');

use App\Core\Database;
use App\Core\PasswordGenerator;
use App\Core\PhoneNumber;

/**
 * Parse CLI arguments supporting --key=value, --key value, and boolean flags.
 *
 * @param array<int, string> $argv
 * @return array<string, string|bool>
 */
function parseOptions(array $argv): array
{
    $options = [];
    $args = array_slice($argv, 1);
    $count = count($args);

    for ($i = 0; $i < $count; $i++) {
        $arg = $args[$i];
        if ($arg === '-h') {
            $options['help'] = true;
            continue;
        }
        if (!str_starts_with($arg, '--')) {
            fwrite(STDERR, "Unknown argument: {$arg}\n");
            exit(1);
        }

        $trimmed = substr($arg, 2);
        if (str_contains($trimmed, '=')) {
            [$key, $value] = explode('=', $trimmed, 2);
            $options[$key] = $value;
        } elseif (in_array($trimmed, ['help', 'dry-run', 'generate-password', 'inactive'], true)) {
            $options[$trimmed] = true;
        } elseif ($i + 1 < $count && !str_starts_with($args[$i + 1], '--')) {
            $options[$trimmed] = $args[++$i];
        } else {
            fwrite(STDERR, "Missing value for --{$trimmed}\n");
            exit(1);
        }
    }

    return $options;
}

function promptLine(string $label, string $default = ''): string
{
    $suffix = $default !== '' ? " [{$default}]" : '';
    fwrite(STDOUT, "{$label}{$suffix}: ");
    $line = fgets(STDIN);
    if ($line === false) {
        return $default;
    }
    $trimmed = trim($line);
    return $trimmed === '' ? $default : $trimmed;
}

function promptPassword(string $label): string
{
    fwrite(STDOUT, "{$label}: ");
    $canHide = PHP_OS_FAMILY !== 'Windows' && function_exists('stream_isatty') && stream_isatty(STDIN);
    if ($canHide) {
        @shell_exec('stty -echo');
    }
    $line = fgets(STDIN);
    if ($canHide) {
        @shell_exec('stty echo');
        fwrite(STDOUT, "\n");
    }
    return $line === false ? '' : trim($line);
}

function printHelp(): void
{
    $usage = <<<'TEXT'
FAMO Admin Account Creator (scripts/create_admin.php)

Usage:
  php scripts/create_admin.php [options]

Options:
  --name=NAME            Full name of the admin (prompted if omitted)
  --phone=PHONE          Iranian mobile number, e.g. 09123456789 (optional, recommended for SMS 2FA)
  --username=USERNAME    Login username (defaults to normalized phone if provided)
  --email=EMAIL          Admin email address (optional)
  --password=PASSWORD    Plaintext password (min 8 chars; prompted if omitted)
  --generate-password    Generate a random 12-char password instead of prompting
  --chat-id=ID           Telegram chat_id (BIGINT, optional)
  --inactive             Create the account in inactive state (is_active = 0)
  --dry-run              Validate inputs and show what would be created without writing to DB
  --help, -h             Show this help message

Examples:
  php scripts/create_admin.php
  php scripts/create_admin.php --name="Ali Rezaei" --phone=09123456789 --generate-password
  php scripts/create_admin.php --name="Ali" --username=ali_admin --email=ali@example.com --dry-run

TEXT;
    fwrite(STDOUT, $usage);
}

$options = parseOptions($argv);

if (!empty($options['help'])) {
    printHelp();
    exit(0);
}

$allowedKeys = ['name', 'phone', 'username', 'email', 'password', 'generate-password', 'chat-id', 'inactive', 'dry-run', 'help'];
foreach (array_keys($options) as $key) {
    if (!in_array($key, $allowedKeys, true)) {
        fwrite(STDERR, "Unknown option: --{$key}\nRun with --help for usage.\n");
        exit(1);
    }
}

$dryRun = !empty($options['dry-run']);
$isActive = empty($options['inactive']) ? 1 : 0;

$name = isset($options['name']) ? trim((string) $options['name']) : promptLine('Full name');
if ($name === '') {
    fwrite(STDERR, "Error: name is required.\n");
    exit(1);
}

$rawPhone = isset($options['phone']) ? trim((string) $options['phone']) : promptLine('Phone (optional, e.g. 09123456789)');
$phone = null;
if ($rawPhone !== '') {
    $phone = PhoneNumber::normalize($rawPhone);
    if ($phone === null) {
        fwrite(STDERR, "Error: invalid Iranian mobile phone number: {$rawPhone}\n");
        exit(1);
    }
}

$defaultUsername = $phone ?? '';
$username = isset($options['username']) ? trim((string) $options['username']) : promptLine('Username', $defaultUsername);
if ($username === '') {
    fwrite(STDERR, "Error: username is required (or provide --phone).\n");
    exit(1);
}
if (PhoneNumber::isValid($username)) {
    $username = (string) PhoneNumber::normalize($username);
}

$rawEmail = isset($options['email']) ? trim((string) $options['email']) : promptLine('Email (optional)');
$email = null;
if ($rawEmail !== '') {
    if (filter_var($rawEmail, FILTER_VALIDATE_EMAIL) === false) {
        fwrite(STDERR, "Error: invalid email address: {$rawEmail}\n");
        exit(1);
    }
    $email = $rawEmail;
}

$rawChatId = isset($options['chat-id']) ? trim((string) $options['chat-id']) : '';
$chatId = null;
if ($rawChatId !== '') {
    if (preg_match('/^-?\d+$/', $rawChatId) !== 1) {
        fwrite(STDERR, "Error: chat-id must be an integer.\n");
        exit(1);
    }
    $chatId = (int) $rawChatId;
}

$generatedPassword = false;
if (!empty($options['generate-password'])) {
    $password = PasswordGenerator::generate(12);
    $generatedPassword = true;
} elseif (isset($options['password'])) {
    $password = (string) $options['password'];
} else {
    $password = promptPassword('Password (min 8 chars, leave empty to auto-generate)');
    if ($password === '') {
        $password = PasswordGenerator::generate(12);
        $generatedPassword = true;
    } else {
        $confirm = promptPassword('Confirm password');
        if ($password !== $confirm) {
            fwrite(STDERR, "Error: passwords do not match.\n");
            exit(1);
        }
    }
}

if (strlen($password) < 8) {
    fwrite(STDERR, "Error: password must be at least 8 characters long.\n");
    exit(1);
}

if ($dryRun) {
    fwrite(STDOUT, "\n[DRY RUN] Would create admin account:\n");
    fwrite(STDOUT, "  Name:      {$name}\n");
    fwrite(STDOUT, "  Username:  {$username}\n");
    fwrite(STDOUT, "  Phone:     " . ($phone ?? '(none)') . "\n");
    fwrite(STDOUT, "  Email:     " . ($email ?? '(none)') . "\n");
    fwrite(STDOUT, "  Chat ID:   " . ($chatId !== null ? (string) $chatId : '(none)') . "\n");
    fwrite(STDOUT, "  Active:    " . ($isActive === 1 ? 'yes' : 'no') . "\n");
    fwrite(STDOUT, "  Password:  " . ($generatedPassword ? '(auto-generated)' : '(provided)') . "\n");
    exit(0);
}

try {
    $db = Database::getConnection();

    // Check for existing username
    $stmt = $db->prepare('SELECT id, role FROM users WHERE username = :username LIMIT 1');
    $stmt->execute(['username' => $username]);
    if ($existing = $stmt->fetch(\PDO::FETCH_ASSOC)) {
        fwrite(STDERR, "Error: username '{$username}' already exists (user id={$existing['id']}, role={$existing['role']}).\n");
        exit(1);
    }

    // Check for existing phone in users
    if ($phone !== null) {
        $stmt = $db->prepare('SELECT id, username, role FROM users WHERE phone = :phone LIMIT 1');
        $stmt->execute(['phone' => $phone]);
        if ($existing = $stmt->fetch(\PDO::FETCH_ASSOC)) {
            fwrite(STDERR, "Error: phone '{$phone}' already exists (user id={$existing['id']}, username={$existing['username']}, role={$existing['role']}).\n");
            exit(1);
        }
    }

    // Check for existing chat_id in users (UNIQUE constraint)
    if ($chatId !== null) {
        $stmt = $db->prepare('SELECT id, username, role FROM users WHERE chat_id = :chat_id LIMIT 1');
        $stmt->execute(['chat_id' => (string) $chatId]);
        if ($existing = $stmt->fetch(\PDO::FETCH_ASSOC)) {
            fwrite(STDERR, "Error: chat_id '{$chatId}' already exists (user id={$existing['id']}, username={$existing['username']}, role={$existing['role']}).\n");
            exit(1);
        }
    }

    $passwordHash = password_hash($password, PASSWORD_DEFAULT);

    $db->beginTransaction();

    $insertAdmin = $db->prepare(
        'INSERT INTO admins (name, phone, chat_id, is_active) VALUES (:name, :phone, :chat_id, :is_active)'
    );
    $insertAdmin->execute([
        'name'      => $name,
        'phone'     => $phone,
        'chat_id'   => $chatId,
        'is_active' => $isActive,
    ]);
    $adminId = (int) $db->lastInsertId();

    $insertUser = $db->prepare(
        'INSERT INTO users (full_name, username, phone, email, password_hash, role, linked_id, is_active, chat_id)
         VALUES (:full_name, :username, :phone, :email, :password_hash, :role, :linked_id, :is_active, :chat_id)'
    );
    $insertUser->execute([
        'full_name'     => $name,
        'username'      => $username,
        'phone'         => $phone,
        'email'         => $email,
        'password_hash' => $passwordHash,
        'role'          => 'admin',
        'linked_id'     => $adminId,
        'is_active'     => $isActive,
        'chat_id'       => $chatId !== null ? (string) $chatId : null,
    ]);
    $userId = (int) $db->lastInsertId();

    $db->commit();

    fwrite(STDOUT, "\nAdmin account created successfully.\n");
    fwrite(STDOUT, "  admins.id: {$adminId}\n");
    fwrite(STDOUT, "  users.id:  {$userId}\n");
    fwrite(STDOUT, "  Name:      {$name}\n");
    fwrite(STDOUT, "  Username:  {$username}\n");
    fwrite(STDOUT, "  Phone:     " . ($phone ?? '(none)') . "\n");
    fwrite(STDOUT, "  Email:     " . ($email ?? '(none)') . "\n");
    fwrite(STDOUT, "  Active:    " . ($isActive === 1 ? 'yes' : 'no') . "\n");
    if ($generatedPassword) {
        fwrite(STDOUT, "  Password:  {$password}\n");
    }
    if ($phone === null) {
        fwrite(STDOUT, "  Note:      No phone set; add one (or email/TOTP) if admin 2FA is enabled.\n");
    }
    exit(0);
} catch (\Throwable $e) {
    if (isset($db) && $db instanceof \PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, "Error: " . $e->getMessage() . "\n");
    exit(1);
}
