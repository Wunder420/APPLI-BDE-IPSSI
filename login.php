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
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $error = 'La page a expiré. Recharge-la puis réessaie.';
    } elseif (isset($_POST['guest'])) {
        continueAsGuest();
        header('Location: index.php');
        exit;
    } else {
        $role = $_POST['role'] ?? '';
        $email = $_POST['email'] ?? '';
        $password = $_POST['password'] ?? '';
        if (is_string($role) && is_string($email) && is_string($password)
            && in_array($role, ['etudiant', 'moderateur'], true)) {
            try {
                if (authenticateUser($email, $password, $role)) {
                    header('Location: index.php');
                    exit;
                }
                $error = 'Identifiant, mot de passe ou type de compte incorrect.';
            } catch (PDOException $exception) {
                error_log($exception->getMessage());
                $error = 'La base de données est indisponible. Démarre MariaDB et importe database/schema.sql.';
            }
        } else {
            $error = 'Identifiant, mot de passe ou type de compte incorrect.';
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
    <title>Connexion · Le BDE IPSSI</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Mono:wght@400;500&family=DM+Sans:wght@400;500;600;700&family=Space+Grotesk:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/app.css">
</head>
<body class="login-page">
    <main class="login-shell">
        <section class="login-visual" aria-label="Bienvenue sur le campus">
            <a class="wordmark login-wordmark" href="./"><span class="mark">b.</span><span>le bde</span></a>
            <div class="login-visual-copy">
                <p class="eyebrow">IPSSI · VIE ÉTUDIANTE</p>
                <h1>Le campus<br>se vit <em>ensemble.</em></h1>
                <p>Les événements, les rencontres et les idées de la communauté étudiante.</p>
            </div>
            <span class="login-visual-index">ESPACE BDE · 2026</span>
        </section>
        <section class="login-panel" aria-labelledby="login-title">
            <div class="login-heading">
                <span class="login-mark">✳</span>
                <p class="eyebrow">TON ESPACE CAMPUS</p>
                <h2 id="login-title">Content de te revoir.</h2>
                <p>Connecte-toi pour continuer.</p>
            </div>

            <div class="login-tabs" role="tablist" aria-label="Type de compte">
                <button class="login-tab is-active" type="button" role="tab" aria-selected="true" data-login-mode="etudiant">Étudiant</button>
                <button class="login-tab" type="button" role="tab" aria-selected="false" data-login-mode="moderateur">Équipe BDE</button>
            </div>
            <p class="login-role-note">Les modérateurs, élèves admin et owner choisissent « Équipe BDE ».</p>

            <?php if ($error !== ''): ?>
                <p class="login-error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
            <?php endif; ?>

            <form class="login-form" method="post" action="login.php" id="login-form">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="role" id="login-role" value="etudiant">
                <label for="email">Adresse e-mail</label>
                <input id="email" name="email" type="email" autocomplete="username" placeholder="prenom.nom@ipssi.fr" required>
                <div class="password-label"><label for="password">Mot de passe</label><span>Compte IPSSI</span></div>
                <input id="password" name="password" type="password" autocomplete="current-password" placeholder="Ton mot de passe" required>
                <button class="login-submit" type="submit">Se connecter <span>→</span></button>
            </form>

            <form class="guest-form" method="post" action="login.php">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                <button class="guest-button" type="submit" name="guest" value="1">Continuer en invité <span>↗</span></button>
            </form>

            <p class="signup-prompt">Pas encore de compte ? <a href="register.php">Créer un compte étudiant</a></p>

            <details class="demo-accounts">
                <summary>Identifiants de démonstration</summary>
                <p><b>Étudiant</b><br>etudiant@ipssi.fr · Campus2026!</p>
                <p><b>Modérateur</b><br>moderateur@ipssi.fr · Bde2026!</p>
                <small>Comptes locaux de démonstration. Change-les avant toute mise en ligne.</small>
            </details>
            <p class="login-footer">Accès invité sans compte · IPSSI</p>
        </section>
    </main>
    <script>
        document.querySelectorAll('[data-login-mode]').forEach((tab) => tab.addEventListener('click', () => {
            document.querySelectorAll('[data-login-mode]').forEach((item) => {
                const active = item === tab;
                item.classList.toggle('is-active', active);
                item.setAttribute('aria-selected', String(active));
            });
            document.querySelector('#login-role').value = tab.dataset.loginMode;
        }));
    </script>
</body>
</html>