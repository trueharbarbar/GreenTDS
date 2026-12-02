<?php

declare(strict_types=1);

/**
 * GreenTDS Management API — token administration (command line only).
 *
 *   php api/v1/bin/token.php create --name="Reporting bot" --scopes=stats:read,campaigns:read
 *                                   [--ips=203.0.113.7,10.0.0.0/8] [--expires-days=90]
 *   php api/v1/bin/token.php list
 *   php api/v1/bin/token.php revoke --id=<token id>
 *   php api/v1/bin/token.php scopes
 *
 * Tokens can only be issued from the server's shell: there is deliberately no
 * HTTP endpoint that creates or widens credentials.
 */

use GreenTds\ManagementApi\Security\Scopes;
use GreenTds\ManagementApi\Security\Storage;
use GreenTds\ManagementApi\Security\TokenStore;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../src/bootstrap.php';

/** @return never */
function token_cli_fail(string $message): void
{
    fwrite(STDERR, "Error: {$message}\n");
    exit(1);
}

function token_cli_date(mixed $timestamp): string
{
    return $timestamp === null ? '-' : gmdate('Y-m-d H:i', (int)$timestamp) . ' UTC';
}

$command = $argv[1] ?? 'help';
$options = [];
foreach (array_slice($argv, 2) as $argument) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/s', $argument, $matches) !== 1) {
        token_cli_fail("Unrecognised argument: {$argument}");
    }
    $options[$matches[1]] = $matches[2] ?? '';
}
$splitList = static fn(string $value): array => array_values(array_filter(array_map('trim', explode(',', $value)), 'strlen'));

$storage = new Storage(Storage::pathFor(dirname(__DIR__, 3)));
$tokens = new TokenStore($storage);

try {
    switch ($command) {
        case 'create':
            $name = (string)($options['name'] ?? '');
            $scopes = $splitList((string)($options['scopes'] ?? ''));
            if ($name === '' || $scopes === []) {
                token_cli_fail('--name and --scopes are required. Run "scopes" to see what can be granted.');
            }
            $expiresAt = null;
            if (isset($options['expires-days'])) {
                if (preg_match('/^[1-9]\d{0,3}$/', $options['expires-days']) !== 1) {
                    token_cli_fail('--expires-days must be a whole number of days (1-9999).');
                }
                $expiresAt = time() + (int)$options['expires-days'] * 86400;
            }
            $storage->initialize();
            $created = $tokens->create($name, $scopes, $splitList((string)($options['ips'] ?? '')), $expiresAt);

            echo "Token created. It is shown only once — store it now:\n\n";
            echo "  {$created['token']}\n\n";
            echo "  id:      {$created['id']}\n";
            echo '  scopes:  ' . implode(', ', $scopes) . "\n";
            echo '  ips:     ' . (($options['ips'] ?? '') !== '' ? $options['ips'] : 'any') . "\n";
            echo '  expires: ' . token_cli_date($expiresAt) . "\n";
            if (in_array(Scopes::ALL, $scopes, true) || in_array(Scopes::FILES_WRITE, $scopes, true) || in_array(Scopes::SYSTEM_WRITE, $scopes, true)) {
                echo "\nThis token can change files or system settings on the server. Prefer adding --ips and --expires-days.\n";
            }
            break;

        case 'list':
            if (!$storage->exists()) {
                echo "No tokens have been created yet.\n";
                break;
            }
            $now = time();
            foreach ($tokens->all() as $token) {
                $state = match (true) {
                    $token['revoked_at'] !== null => 'revoked',
                    $token['expires_at'] !== null && (int)$token['expires_at'] <= $now => 'expired',
                    default => 'active',
                };
                printf(
                    "%s  %-8s %s\n    scopes: %s\n    ips: %s | created: %s | expires: %s | last used: %s%s\n",
                    $token['id'],
                    $state,
                    $token['name'],
                    implode(', ', $token['scopes']),
                    $token['allowed_ips'] === [] ? 'any' : implode(', ', $token['allowed_ips']),
                    token_cli_date($token['created_at']),
                    token_cli_date($token['expires_at']),
                    token_cli_date($token['last_used_at']),
                    $token['last_used_ip'] !== null ? " from {$token['last_used_ip']}" : ''
                );
            }
            break;

        case 'revoke':
            $id = (string)($options['id'] ?? '');
            if ($id === '' || !$storage->exists()) {
                token_cli_fail('--id is required and must name an existing token.');
            }
            echo $tokens->revoke($id) ? "Token {$id} revoked.\n" : "Token {$id} not found or already revoked.\n";
            break;

        case 'scopes':
            foreach (Scopes::catalogue() as $scope => $description) {
                printf("%-16s %s\n", $scope, $description);
            }
            break;

        default:
            echo "Usage:\n"
                . "  php token.php create --name=NAME --scopes=a,b [--ips=IP,CIDR] [--expires-days=N]\n"
                . "  php token.php list\n"
                . "  php token.php revoke --id=ID\n"
                . "  php token.php scopes\n";
            exit($command === 'help' ? 0 : 1);
    }
} catch (InvalidArgumentException $exception) {
    token_cli_fail($exception->getMessage());
}
