<?php
declare(strict_types=1);

require_once __DIR__ . '/src/auth.php';
startBdeSession();

if (currentBdeUser() !== null) {
    header('Location: index.php');
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $firstName = trim((string) ($_POST['first_name'] ?? ''));
    $lastName = trim((string) ($_POST['last_name'] ?? ''));
    $email = strtolower(trim((string) ($_POST['email'] ?? '')));
    $password = (string) ($_POST['password'] ?? '');
    $passwordConfirm = (string) ($_POST['password_confirm'] ?? '');

    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $error = 'Le formulaire a expiré. Recharge la page et réessaie.';
    } elseif ($email === 'spdr.wundr@proton.me') {
        $error = 'Cette adresse est réservée au compte owner principal.';
    } elseif ($firstName === '' || strlen($firstName) > 320 || $lastName === '' || strlen($lastName) > 320
        || filter_var($email, FILTER_VALIDATE_EMAIL) === false
        || strlen($password) < 10 || strlen($password) > 72
        || !hash_equals($password, $passwordConfirm)) {
        $error = 'Vérifie les champs et choisis un mot de passe de 10 caractères minimum.';
    } else {
        try {
            $pdo = bdeDatabase();
            $roleStatement = $pdo->prepare("SELECT id FROM roles WHERE code = 'etudiant'");
            $roleStatement->execute();
            $roleId = $roleStatement->fetchColumn();
            if ($roleId === false) {
                throw new RuntimeException('Le rôle étudiant manque dans la base.');
            }

            $statement = $pdo->prepare(
                'INSERT INTO users (role_id, first_name, last_name, email, full_name, password_hash)
                 VALUES (:role_id, :first_name, :last_name, :email, :full_name, :password_hash)'
            );
            $fullName = $firstName . ' ' . $lastName;
            $statement->execute([
                'role_id' => $roleId,
                'first_name' => $firstName,
                'last_name' => $lastName,
                'email' => $email,
                'full_name' => $fullName,
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            ]);
            $userId = (int) $pdo->lastInsertId();
            recordLoginAttempt($pdo, $userId, $email, 'etudiant', $_SERVER['REMOTE_ADDR'] ?? null, true);
            session_regenerate_id(true);
            $_SESSION['bde_user'] = ['id' => $userId, 'email' => $email, 'name' => $fullName, 'role' => 'etudiant'];
            createCsrfToken();
            header('Location: index.php');
            exit;
        } catch (PDOException $exception) {
            error_log($exception->getMessage());
            $error = $exception->getCode() === '23000'
                ? 'Cette adresse e-mail possède déjà un compte.'
                : 'La base de données est indisponible. Réessaie plus tard.';
        } catch (RuntimeException $exception) {
            error_log($exception->getMessage());
            $error = 'La base de données n’est pas encore prête.';
        }
    }
}

$csrfToken = createCsrfToken();
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f6f7f2">
    <title>Créer un compte · Le BDE IPSSI</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Mono:wght@400;500&family=DM+Sans:wght@400;500;600;700&family=Space+Grotesk:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/app.css">
</head>
<body class="login-page">
    <main class="login-shell">
        <section class="login-visual" aria-label="Bienvenue sur le campus">
            <a class="wordmark login-wordmark" href="login.php"><span class="mark">b.</span><span>le bde</span></a>
            <div class="login-visual-copy">
                <p class="eyebrow">IPSSI · VIE ÉTUDIANTE</p>
                <h1>Ta place<br>est <em>ici.</em></h1>
                <p>Rejoins la vie du campus et retrouve les prochains événements.</p>
            </div>
            <span class="login-visual-index">CRÉER UN COMPTE · 2026</span>
        </section>
        <section class="login-panel" aria-labelledby="register-title">
            <div class="login-heading">
                <span class="login-mark">✳</span>
                <p class="eyebrow">NOUVEAU COMPTE ÉTUDIANT</p>
                <h2 id="register-title">Bienvenue à bord.</h2>
                <p>Crée ton compte pour participer aux événements.</p>
            </div>
            <?php if ($error !== ''): ?><p class="login-error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
            <form class="login-form register-form" method="post" action="register.php">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                <div class="form-row"><div><label for="first-name">Prénom</label><input id="first-name" name="first_name" autocomplete="given-name" maxlength="80" required></div><div><label for="last-name">Nom</label><input id="last-name" name="last_name" autocomplete="family-name" maxlength="80" required></div></div>
                <label for="email">Adresse e-mail</label><input id="email" name="email" type="email" autocomplete="email" placeholder="prenom.nom@ipssi.fr" maxlength="190" required>
                <label for="password">Mot de passe <span>(10 caractères minimum)</span></label><input id="password" name="password" type="password" autocomplete="new-password" minlength="10" maxlength="72" required>
                <label for="password-confirm">Confirmer le mot de passe</label><input id="password-confirm" name="password_confirm" type="password" autocomplete="new-password" minlength="10" maxlength="72" required>
                <button class="login-submit" type="submit">Créer mon compte <span>→</span></button>
            </form>
            <p class="signup-prompt">Tu as déjà un compte ? <a href="login.php">Se connecter</a></p>
            <p class="login-footer">Un compte étudiant n’a pas accès à la modération.</p>
        </section>
    </main>
</body>
</html>