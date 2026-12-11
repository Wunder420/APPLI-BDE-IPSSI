<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/src/database.php';

function readHiddenPassword(): string
{
    fwrite(STDOUT, 'Mot de passe owner (saisie masquée) : ');
    $terminalState = trim((string) shell_exec('stty -g 2>/dev/null'));
    if ($terminalState !== '') {
        shell_exec('stty -echo');
    }
    try {
        $password = trim((string) fgets(STDIN));
    } finally {
        if ($terminalState !== '') {
            shell_exec('stty ' . escapeshellarg($terminalState));
            fwrite(STDOUT, PHP_EOL);
        }
    }
    return $password;
}

try {
    $pdo = bdeDatabase();
    $ownerEmail = 'spdr.wundr@proton.me';
    $check = $pdo->prepare("SELECT id FROM users WHERE email = :email OR role_id = (SELECT id FROM roles WHERE code = 'owner') LIMIT 1");
    $check->execute(['email' => $ownerEmail]);
    if ($check->fetchColumn() !== false) {
        fwrite(STDERR, "Un owner ou ce courriel existe déjà; aucun changement effectué.\n");
        exit(1);
    }

    $password = readHiddenPassword();
    if (strlen($password) < 8 || strlen($password) > 72) {
        fwrite(STDERR, "Le mot de passe doit contenir entre 8 et 72 octets. Aucun compte créé.\n");
        exit(1);
    }

    $roleStatement = $pdo->prepare("SELECT id FROM roles WHERE code = 'owner'");
    $roleStatement->execute();
    $roleId = $roleStatement->fetchColumn();
    if ($roleId === false) {
        throw new RuntimeException('Le rôle owner manque. Importe la migration SQL avant de lancer ce script.');
    }

    $statement = $pdo->prepare(
        'INSERT INTO users (role_id, first_name, last_name, email, full_name, password_hash)
         VALUES (:role_id, :first_name, :last_name, :email, :full_name, :password_hash)'
    );
    $statement->execute([
        'role_id' => $roleId,
        'first_name' => 'Wunder',
        'last_name' => 'Owner',
        'email' => $ownerEmail,
        'full_name' => 'Wunder Owner',
        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
    ]);
    fwrite(STDOUT, "Compte owner créé pour {$ownerEmail}. Le mot de passe n’a pas été enregistré en clair.\n");
} catch (Throwable $exception) {
    fwrite(STDERR, "Création du owner impossible : {$exception->getMessage()}\n");
    exit(1);
}