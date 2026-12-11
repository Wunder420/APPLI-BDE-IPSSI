<?php
declare(strict_types=1);

require_once __DIR__ . '/src/auth.php';
startBdeSession();

$user = currentBdeUser();
if ($user === null) {
    header('Location: login.php');
    exit;
}

$isOwner = isBdeOwner($user);
$isModerator = in_array($user['role'], ['moderateur', 'admin', 'eleve_admin', 'owner'], true);
$hasProfile = $user['role'] !== 'invite';
$csrfToken = createCsrfToken();
$databaseError = '';
$eventError = '';
$appointmentError = '';
$mediaError = '';
$accountError = '';
$pointsError = '';
$pdo = null;

try {
    $pdo = bdeDatabase();
} catch (PDOException $exception) {
    error_log($exception->getMessage());
    $databaseError = 'La base de données est indisponible. Les événements affichés sont des exemples.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['logout'])) {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        exit('Jeton de sécurité invalide.');
    }
    logoutBdeUser();
    header('Location: login.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_event'])) {
    requireModerator();
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $eventError = 'Le formulaire a expiré. Recharge la page et réessaie.';
    } elseif (!$pdo instanceof PDO) {
        $eventError = 'Impossible d’enregistrer : démarre MariaDB et importe database/schema.sql.';
    } else {
        $title = trim((string) ($_POST['title'] ?? ''));
        $description = trim((string) ($_POST['description'] ?? ''));
        $category = (string) ($_POST['category'] ?? '');
        $location = trim((string) ($_POST['location'] ?? ''));
        $startInput = (string) ($_POST['starts_at'] ?? '');
        $endInput = (string) ($_POST['ends_at'] ?? '');
        $status = (string) ($_POST['status'] ?? 'brouillon');
        $startDate = DateTimeImmutable::createFromFormat('Y-m-d\\TH:i', $startInput);
        $endDate = $endInput === '' ? null : DateTimeImmutable::createFromFormat('Y-m-d\\TH:i', $endInput);
        $capacityInput = (string) ($_POST['capacity'] ?? '');
        $capacity = $capacityInput === '' ? null : filter_var($capacityInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10000]]);
        $points = filter_var($_POST['points'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100]]);
        $allowedCategories = ['soiree', 'atelier', 'sport', 'campus'];
        $allowedStatuses = ['brouillon', 'publie'];

        if ($title === '' || strlen($title) > 160 || $description === '' || strlen($description) > 5000
            || $location === '' || strlen($location) > 160 || !in_array($category, $allowedCategories, true)
            || !$startDate || !in_array($status, $allowedStatuses, true) || $points === false
            || ($capacityInput !== '' && $capacity === false)
            || ($endInput !== '' && (!$endDate || $endDate <= $startDate))) {
            $eventError = 'Vérifie les champs : le titre, la description, la date, le lieu et la catégorie sont obligatoires.';
        } else {
            try {
                $statement = $pdo->prepare(
                    'INSERT INTO events (title, description, category, starts_at, ends_at, location, capacity, points, status, created_by)
                     VALUES (:title, :description, :category, :starts_at, :ends_at, :location, :capacity, :points, :status, :created_by)'
                );
                $statement->execute([
                    'title' => $title,
                    'description' => $description,
                    'category' => $category,
                    'starts_at' => $startDate->format('Y-m-d H:i:s'),
                    'ends_at' => $endDate?->format('Y-m-d H:i:s'),
                    'location' => $location,
                    'capacity' => $capacity === false ? null : $capacity,
                    'points' => $points,
                    'status' => $status,
                    'created_by' => $user['id'],
                ]);
                header('Location: index.php?view=moderation&created=1');
                exit;
            } catch (PDOException $exception) {
                error_log($exception->getMessage());
                $eventError = 'L’événement n’a pas pu être enregistré.';
            }
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_event_status'])) {
    requireModerator();
    $eventId = filter_var($_POST['event_id'] ?? null, FILTER_VALIDATE_INT);
    $status = (string) ($_POST['status'] ?? '');
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null) || !$eventId || !in_array($status, ['brouillon', 'publie', 'annule'], true)) {
        http_response_code(400);
        exit('Demande de modération invalide.');
    }
    $statement = $pdo->prepare('UPDATE events SET status = :status WHERE id = :id');
    $statement->execute(['status' => $status, 'id' => $eventId]);
    header('Location: index.php?view=moderation&tab=events');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_event'])) {
    requireModerator();
    $eventId = filter_var($_POST['event_id'] ?? null, FILTER_VALIDATE_INT);
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null) || !$eventId || !$pdo instanceof PDO) {
        http_response_code(400);
        exit('Demande de suppression invalide.');
    }

    try {
        $pdo->beginTransaction();
        $statement = $pdo->prepare('SELECT file_path FROM event_media WHERE event_id = :event_id FOR UPDATE');
        $statement->execute(['event_id' => $eventId]);
        $mediaPaths = $statement->fetchAll(PDO::FETCH_COLUMN);
        $statement = $pdo->prepare('DELETE FROM events WHERE id = :event_id');
        $statement->execute(['event_id' => $eventId]);
        if ($statement->rowCount() === 0) {
            $pdo->rollBack();
            header('Location: index.php?view=moderation&tab=events');
            exit;
        }
        $pdo->commit();

        foreach ($mediaPaths as $mediaPath) {
            if (is_string($mediaPath) && str_starts_with($mediaPath, 'uploads/events/')) {
                $filename = basename($mediaPath);
                $absolutePath = __DIR__ . '/uploads/events/' . $filename;
                if (is_file($absolutePath)) {
                    unlink($absolutePath);
                }
            }
        }

        header('Location: index.php?view=moderation&tab=events&deleted=1');
        exit;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log($exception->getMessage());
        http_response_code(500);
        exit('L’événement n’a pas pu être supprimé.');
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_appointment'])) {
    if ($user['role'] !== 'etudiant') {
        http_response_code(403);
        exit('Connecte-toi avec un compte étudiant pour demander un rendez-vous.');
    }
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null) || !$pdo instanceof PDO) {
        $appointmentError = 'La demande n’a pas pu être envoyée. Recharge la page et vérifie MariaDB.';
    } else {
        $topic = trim((string) ($_POST['topic'] ?? ''));
        $dateInput = (string) ($_POST['date'] ?? '');
        $timeInput = (string) ($_POST['time'] ?? '');
        $assignedInput = (string) ($_POST['assigned_to'] ?? '');
        $message = trim((string) ($_POST['message'] ?? ''));
        $appointmentDate = DateTimeImmutable::createFromFormat('Y-m-d\\TH:i', $dateInput . 'T' . $timeInput);
        $assignedTo = $assignedInput === '' ? null : filter_var($assignedInput, FILTER_VALIDATE_INT);
        $allowedTopics = ['Proposer un événement', 'Vie associative', 'Bien-être et écoute', 'Cyber & données', 'Autre sujet'];
        $validAssignee = true;
        if ($assignedTo !== null && $assignedTo !== false) {
            $assigneeCheck = $pdo->prepare(
                "SELECT COUNT(*) FROM users
                 INNER JOIN roles ON roles.id = users.role_id
                 WHERE users.id = :id AND users.is_active = 1 AND roles.code IN ('moderateur', 'admin')"
            );
            $assigneeCheck->execute(['id' => $assignedTo]);
            $validAssignee = (int) $assigneeCheck->fetchColumn() === 1;
        }

        if (!in_array($topic, $allowedTopics, true) || !$appointmentDate || $appointmentDate <= new DateTimeImmutable('now')
            || strlen($message) > 600 || ($assignedInput !== '' && !$assignedTo) || !$validAssignee) {
            $appointmentError = 'Vérifie le sujet, le créneau choisi et la longueur du message.';
        } else {
            $statement = $pdo->prepare(
                "INSERT INTO appointments (user_id, assigned_to, topic, starts_at, message, status)
                 VALUES (:user_id, :assigned_to, :topic, :starts_at, :message, 'demande')"
            );
            $statement->execute([
                'user_id' => $user['id'],
                'assigned_to' => $assignedTo,
                'topic' => $topic,
                'starts_at' => $appointmentDate->format('Y-m-d H:i:s'),
                'message' => $message === '' ? null : $message,
            ]);
            header('Location: index.php?view=rendezvous&appointment=sent');
            exit;
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_appointment_status'])) {
    requireModerator();
    $appointmentId = filter_var($_POST['appointment_id'] ?? null, FILTER_VALIDATE_INT);
    $status = (string) ($_POST['update_appointment_status'] ?? '');
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null) || !$appointmentId || !in_array($status, ['confirme', 'annule'], true)) {
        http_response_code(400);
        exit('Demande de rendez-vous invalide.');
    }
    $statement = $pdo->prepare('UPDATE appointments SET status = :status, assigned_to = :assigned_to WHERE id = :id');
    $statement->execute(['status' => $status, 'assigned_to' => $status === 'confirme' ? $user['id'] : null, 'id' => $appointmentId]);
    header('Location: index.php?view=moderation&tab=appointments');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['upload_event_media'])) {
    requireModerator();
    $eventId = filter_var($_POST['event_id'] ?? null, FILTER_VALIDATE_INT);
    $altText = trim((string) ($_POST['alt_text'] ?? ''));
    $file = $_FILES['event_image'] ?? null;
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null) || !$pdo instanceof PDO || !$eventId || $altText === '' || strlen($altText) > 200
        || !is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || ($file['size'] ?? 0) > 5 * 1024 * 1024) {
        $mediaError = 'Choisis une image de moins de 5 Mo et ajoute un texte alternatif.';
    } else {
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        $imageInfo = @getimagesize($file['tmp_name']);
        if (!isset($extensions[$mime]) || $imageInfo === false) {
            $mediaError = 'Formats acceptés : JPEG, PNG ou WebP.';
        } else {
            $uploadDirectory = __DIR__ . '/uploads/events';
            if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true) && !is_dir($uploadDirectory)) {
                $mediaError = 'Le dossier de photos ne peut pas être créé.';
            } else {
                $filename = bin2hex(random_bytes(16)) . '.' . $extensions[$mime];
                $targetPath = $uploadDirectory . '/' . $filename;
                if (!move_uploaded_file($file['tmp_name'], $targetPath)) {
                    $mediaError = 'La photo n’a pas pu être enregistrée.';
                } else {
                    try {
                        $statement = $pdo->prepare(
                            'INSERT INTO event_media (event_id, uploaded_by, file_path, alt_text)
                             VALUES (:event_id, :uploaded_by, :file_path, :alt_text)'
                        );
                        $statement->execute([
                            'event_id' => $eventId,
                            'uploaded_by' => $user['id'],
                            'file_path' => 'uploads/events/' . $filename,
                            'alt_text' => $altText,
                        ]);
                        header('Location: index.php?view=moderation&tab=media&uploaded=1');
                        exit;
                    } catch (PDOException $exception) {
                        unlink($targetPath);
                        error_log($exception->getMessage());
                        $mediaError = 'La photo n’a pas pu être associée à l’événement.';
                    }
                }
            }
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['change_account_role'])) {
    if (!$isOwner) {
        http_response_code(403);
        exit('Seul le owner peut modifier les rôles.');
    }
    $targetId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
    $targetRole = (string) ($_POST['target_role'] ?? '');
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null) || !$targetId || !in_array($targetRole, ['etudiant', 'eleve_admin'], true)) {
        http_response_code(400);
        exit('Modification de rôle invalide.');
    }
    $statement = $pdo->prepare(
        "UPDATE users
         SET role_id = (SELECT id FROM roles WHERE code = :target_role)
         WHERE id = :user_id AND id <> :owner_id
           AND role_id IN (SELECT id FROM roles WHERE code IN ('etudiant', 'eleve_admin'))"
    );
    $statement->execute(['target_role' => $targetRole, 'user_id' => $targetId, 'owner_id' => $user['id']]);
    if ($statement->rowCount() === 0) {
        $accountError = 'Ce compte est déjà dans ce rôle ou ne peut pas être modifié.';
    } else {
        header('Location: index.php?view=moderation&tab=accounts');
        exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['adjust_member_points'])) {
    if (!$isOwner) {
        http_response_code(403);
        exit('Seul le super owner peut modifier les points.');
    }
    $targetId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
    $pointsDelta = filter_var($_POST['points_delta'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => -10000, 'max_range' => 10000]]);
    $reason = trim((string) ($_POST['reason'] ?? ''));
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null) || !$targetId || $pointsDelta === false || $pointsDelta === 0 || $reason === '' || strlen($reason) > 255) {
        http_response_code(400);
        exit('Modification des points invalide.');
    }
    if (!$pdo instanceof PDO) {
        $pointsError = 'La base de données est indisponible : les points n’ont pas été modifiés.';
    } else {
        $statement = $pdo->prepare(
            "INSERT INTO point_adjustments (user_id, changed_by, points_delta, reason)
             SELECT users.id, :changed_by, :points_delta, :reason
             FROM users INNER JOIN roles ON roles.id = users.role_id
             WHERE users.id = :user_id AND users.is_active = 1 AND roles.code = 'etudiant'"
        );
        $statement->execute([
            'changed_by' => $user['id'],
            'points_delta' => $pointsDelta,
            'reason' => $reason,
            'user_id' => $targetId,
        ]);
        if ($statement->rowCount() !== 1) {
            $pointsError = 'Ce compte étudiant est introuvable ou inactif.';
        } else {
            header('Location: index.php?view=classement&points_updated=1');
            exit;
        }
    }
}

$eventRows = [];
$moderationRows = [];
$appointmentRows = [];
$moderators = [];
$mediaRows = [];
$accountRows = [];
$rankingRows = [];
$currentPoints = 0;
if ($pdo instanceof PDO) {
    $statement = $pdo->query("SELECT events.id, events.title, events.description, events.category, events.starts_at, events.ends_at, events.location, events.capacity, events.points, events.status, (SELECT event_media.file_path FROM event_media WHERE event_media.event_id = events.id ORDER BY event_media.id DESC LIMIT 1) AS image_path FROM events WHERE events.status = 'publie' AND events.starts_at >= NOW() ORDER BY events.starts_at ASC");
    $eventRows = $statement->fetchAll();
    $statement = $pdo->query(
        "SELECT users.id, users.full_name,
            GREATEST(0,
                COALESCE((SELECT SUM(events.points)
                    FROM event_participations
                    INNER JOIN events ON events.id = event_participations.event_id
                    WHERE event_participations.user_id = users.id AND event_participations.status = 'present'), 0)
                + COALESCE((SELECT SUM(point_adjustments.points_delta)
                    FROM point_adjustments WHERE point_adjustments.user_id = users.id), 0)
            ) AS points
         FROM users
         INNER JOIN roles ON roles.id = users.role_id
         WHERE users.is_active = 1 AND roles.code = 'etudiant'
         ORDER BY points DESC, users.full_name ASC"
    );
    $rankingRows = $statement->fetchAll();
    foreach ($rankingRows as $rankingRow) {
        if ((int) $rankingRow['id'] === (int) ($user['id'] ?? 0)) {
            $currentPoints = (int) $rankingRow['points'];
            break;
        }
    }
    $statement = $pdo->prepare("SELECT users.id, users.full_name FROM users INNER JOIN roles ON roles.id = users.role_id WHERE users.is_active = 1 AND roles.code IN ('moderateur', 'admin', 'eleve_admin', 'owner') ORDER BY users.full_name");
    $statement->execute();
    $moderators = $statement->fetchAll();
    if ($isModerator) {
        $statement = $pdo->query('SELECT id, title, category, starts_at, status FROM events ORDER BY starts_at DESC LIMIT 50');
        $moderationRows = $statement->fetchAll();
        $statement = $pdo->query('SELECT appointments.id, appointments.topic, appointments.starts_at, appointments.message, appointments.status, users.full_name AS requester_name, assigned.full_name AS assignee_name FROM appointments INNER JOIN users ON users.id = appointments.user_id LEFT JOIN users AS assigned ON assigned.id = appointments.assigned_to ORDER BY appointments.starts_at ASC LIMIT 100');
        $appointmentRows = $statement->fetchAll();
        $statement = $pdo->query('SELECT event_media.id, event_media.file_path, event_media.alt_text, event_media.uploaded_at, events.title AS event_title FROM event_media INNER JOIN events ON events.id = event_media.event_id ORDER BY event_media.uploaded_at DESC LIMIT 60');
        $mediaRows = $statement->fetchAll();
        if ($isOwner) {
            $statement = $pdo->query("SELECT users.id, users.first_name, users.last_name, users.email, roles.code AS role FROM users INNER JOIN roles ON roles.id = users.role_id WHERE roles.code IN ('etudiant', 'eleve_admin') ORDER BY roles.code DESC, users.last_name, users.first_name");
            $accountRows = $statement->fetchAll();
        }
    } elseif ($user['role'] === 'etudiant') {
        $statement = $pdo->prepare('SELECT appointments.id, appointments.topic, appointments.starts_at, appointments.message, appointments.status, assigned.full_name AS assignee_name FROM appointments LEFT JOIN users AS assigned ON assigned.id = appointments.assigned_to WHERE appointments.user_id = :user_id ORDER BY appointments.starts_at DESC LIMIT 30');
        $statement->execute(['user_id' => $user['id']]);
        $appointmentRows = $statement->fetchAll();
    }
}

$categoryLabels = ['soiree' => 'SOIRÉE', 'atelier' => 'ATELIER', 'sport' => 'SPORT', 'campus' => 'VIE DU CAMPUS'];
$monthLabels = [1 => 'JAN', 'FÉV', 'MAR', 'AVR', 'MAI', 'JUN', 'JUI', 'AOÛ', 'SEP', 'OCT', 'NOV', 'DÉC'];
$publicEvents = array_map(static function (array $event) use ($categoryLabels, $monthLabels): array {
    $start = new DateTimeImmutable($event['starts_at']);
    $time = $start->format('H:i');
    if ($event['ends_at'] !== null) {
        $time .= ' — ' . (new DateTimeImmutable($event['ends_at']))->format('H:i');
    }
    return [
        'id' => (string) $event['id'],
        'day' => $start->format('d'),
        'month' => $monthLabels[(int) $start->format('n')],
        'title' => $event['title'],
        'description' => $event['description'],
        'category' => $event['category'],
        'categoryLabel' => $categoryLabels[$event['category']] ?? 'ÉVÉNEMENT',
        'time' => $time,
        'place' => $event['location'],
        'points' => (int) $event['points'],
        'image' => $event['image_path'],
    ];
}, $eventRows);

$requestedView = (string) ($_GET['view'] ?? 'agenda');
$allowedViews = ['agenda', 'rendezvous', 'veille', 'shop'];
if ($hasProfile) {
    $allowedViews[] = 'messages';
    $allowedViews[] = 'classement';
}
if ($isModerator) {
    $allowedViews[] = 'moderation';
}
$initialView = in_array($requestedView, $allowedViews, true) ? $requestedView : 'agenda';
$allowedAdminTabs = ['events', 'appointments', 'media'];
if ($isOwner) {
    $allowedAdminTabs[] = 'accounts';
}
$initialAdminTab = in_array($_GET['tab'] ?? '', $allowedAdminTabs, true) ? (string) $_GET['tab'] : 'events';
$roleLabel = ['moderateur' => 'Modérateur', 'admin' => 'Administrateur', 'eleve_admin' => 'Élève admin', 'owner' => 'Owner', 'etudiant' => 'Étudiant', 'invite' => 'Invité'][$user['role']] ?? 'Membre';
$initials = strtoupper(substr($user['name'], 0, 1));
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#f6f7f2">
    <title>Le BDE — La vie du campus</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Mono:wght@400;500&family=DM+Sans:wght@400;500;600;700&family=Space+Grotesk:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/app.css">
    <script defer src="assets/js/app.js"></script>
</head>
<body>
    <div class="app-frame">
        <aside class="desktop-rail" aria-label="Navigation principale">
            <a class="wordmark" href="#agenda" aria-label="Le BDE, accueil"><span class="mark">b.</span><span>le bde</span></a>
            <p class="rail-label">CAMPUS</p>
            <nav class="rail-nav">
                <button class="nav-link is-active" type="button" data-view="agenda"><span class="nav-icon">▦</span>Agenda</button>
                <?php if ($hasProfile): ?><button class="nav-link" type="button" data-view="profil"><span class="nav-icon">◉</span>Mon profil</button><?php endif; ?>
                <?php if ($hasProfile): ?><button class="nav-link" type="button" data-view="classement"><span class="nav-icon">#</span>Classement</button><?php endif; ?>
                <button class="nav-link" type="button" data-view="shop"><span class="nav-icon">▣</span>Shop</button>
                <button class="nav-link" type="button" data-view="rendezvous"><span class="nav-icon">↗</span>Rendez-vous</button>
                <button class="nav-link" type="button" data-view="veille"><span class="nav-icon">⌁</span>Veille cyber & data</button>
                <?php if ($hasProfile): ?><button class="nav-link" type="button" data-view="messages"><span class="nav-icon">✉</span>Messages</button><?php endif; ?>
                <?php if ($isModerator): ?>
                    <button class="nav-link" type="button" data-view="moderation"><span class="nav-icon">＋</span>Modération</button>
                <?php endif; ?>
            </nav>
            <div class="rail-note"><span class="online-dot"></span><span>Le campus est en mouvement.</span></div>
            <span class="rail-version">ASSOCIATION ÉTUDIANTE · 2026</span>
        </aside>

        <div class="app-main">
            <header class="topbar">
                <a class="wordmark mobile-wordmark" href="#agenda" aria-label="Le BDE, accueil"><span class="mark">b.</span><span>le bde</span></a>
                <span class="campus-label">CAMPUS · VIE ÉTUDIANTE</span>
                <span class="role-label"><?= htmlspecialchars($roleLabel, ENT_QUOTES, 'UTF-8') ?></span>
                <?php if ($hasProfile): ?><button class="avatar-button" type="button" data-view="profil" aria-label="Ouvrir mon profil"><?= htmlspecialchars($initials, ENT_QUOTES, 'UTF-8') ?></button><?php endif; ?>
                <form class="logout-form" method="post" action="index.php">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                    <button type="submit" name="logout" value="1">Déconnexion</button>
                </form>
            </header>

            <main id="main-content">
                <?php if ($databaseError !== ''): ?>
                    <p class="database-notice" role="status"><?= htmlspecialchars($databaseError, ENT_QUOTES, 'UTF-8') ?></p>
                <?php endif; ?>
                <section class="view is-visible" id="view-agenda" aria-labelledby="page-title">
                    <div class="page-heading">
                        <div><p class="eyebrow"><span id="today-label">CAMPUS</span> <span class="live-dot"></span></p><h1 id="page-title">La vie du campus<span class="title-dot">.</span></h1><p class="subheading">Les bons moments, ça se prévoit.</p></div>
                        <button class="icon-button notification-button" type="button" aria-label="Notifications" title="Notifications">♧<span class="notification-dot"></span></button>
                    </div>

                    <section class="feature-event" aria-label="Événement à la une">
                        <img src="https://images.unsplash.com/photo-1523580494863-6f3031224c94?auto=format&fit=crop&w=1400&q=85" alt="Étudiants réunis sur un campus" loading="eager">
                        <div class="feature-shade"></div>
                        <div class="feature-content"><span class="feature-tag"><span></span> À LA UNE · 12 DÉC</span><h2>On se retrouve<br>au marché de Noël.</h2><p>Chocolat chaud, stands étudiants et playlist de promo.</p><button class="feature-action" type="button" data-scroll-events>Voir l’événement <span>↘</span></button></div>
                        <span class="feature-number">01 <i>/ 04</i></span>
                    </section>

                    <div class="section-heading event-heading" id="events-list"><div><p class="eyebrow">À NE PAS RATER</p><h2>Les prochains rendez-vous</h2></div><button class="text-action" type="button" data-view="agenda">Tout voir <span>→</span></button></div>
                    <div class="filter-row" role="group" aria-label="Filtrer les événements">
                        <button class="filter-chip is-selected" type="button" data-filter="all" aria-pressed="true">Tout</button>
                        <button class="filter-chip" type="button" data-filter="campus" aria-pressed="false">Campus</button>
                        <button class="filter-chip" type="button" data-filter="soiree" aria-pressed="false">Soirées</button>
                        <button class="filter-chip" type="button" data-filter="atelier" aria-pressed="false">Ateliers</button>
                        <button class="filter-chip" type="button" data-filter="sport" aria-pressed="false">Sport</button>
                    </div>
                    <div class="event-list" id="event-list" aria-live="polite"></div>
                    <p class="demo-caption"><?= $databaseError === '' ? 'Événements publiés par le BDE · places selon disponibilité.' : 'Événements de démonstration · dates à confirmer par le BDE.' ?></p>
                </section>

                <?php if ($hasProfile): ?>
                <section class="view" id="view-profil" aria-labelledby="profile-title" hidden>
                    <div class="page-heading"><div><p class="eyebrow">TON ESPACE</p><h1 id="profile-title">Mon profil<span class="title-dot">.</span></h1><p class="subheading">Chaque moment partagé compte.</p></div><button class="avatar-button large-avatar" type="button" aria-label="Profil de <?= htmlspecialchars($user['name'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($initials, ENT_QUOTES, 'UTF-8') ?></button></div>
                    <div class="profile-hero"><div class="profile-avatar"><?= htmlspecialchars($initials, ENT_QUOTES, 'UTF-8') ?></div><div><span class="member-label"><?= $isModerator ? 'ÉQUIPE DU BDE' : 'MEMBRE IPSSI' ?></span><h2><?= htmlspecialchars($user['name'], ENT_QUOTES, 'UTF-8') ?></h2><p><?= htmlspecialchars($roleLabel, ENT_QUOTES, 'UTF-8') ?> · IPSSI</p></div><button class="edit-profile" type="button" data-toast="La modification du profil sera bientôt disponible." aria-label="Modifier le profil">✎</button></div>
                    <section class="points-panel"><div class="points-top"><div><p class="eyebrow">TON COMPTEUR CAMPUS</p><strong id="points-total"><?= $currentPoints ?></strong><span>points</span></div><div class="points-stamp">✳</div></div><div class="points-track"><span id="points-progress"></span></div><div class="points-foot"><span>Encore <b id="points-next">0</b> pts</span><span>PALIER SUIVANT · 200 PTS</span></div><p class="points-note">Les points sont calculés à partir des présences confirmées.</p></section>
                    <div class="section-heading"><div><p class="eyebrow">TES PETITES VICTOIRES</p><h2>Badges débloqués</h2></div><span class="count-label">02 / 05</span></div>
                    <div class="badge-grid"><article class="badge-item"><span class="badge-icon badge-coral">✳</span><h3>Premier pas</h3><p>Ton premier événement</p></article><article class="badge-item"><span class="badge-icon badge-yellow">↗</span><h3>Bien entouré·e</h3><p>3 événements partagés</p></article><article class="badge-item badge-locked"><span class="badge-icon">⌁</span><h3>Curieux·se</h3><p>Prochainement</p></article></div>
                    <div class="section-heading history-heading"><div><p class="eyebrow">TES DERNIÈRES SORTIES</p><h2>Mon activité</h2></div></div>
                    <div id="activity-list" class="activity-list"></div>
                </section>
                <?php endif; ?>

                <?php if ($hasProfile): ?>
                <section class="view" id="view-classement" aria-labelledby="ranking-title" hidden>
                    <div class="page-heading"><div><p class="eyebrow">POINTS DU CAMPUS</p><h1 id="ranking-title">Classement<span class="title-dot">.</span></h1><p class="subheading">Les présences confirmées font avancer le classement.</p></div><span class="appointment-mark">#</span></div>
                    <?php if (isset($_GET['points_updated'])): ?><p class="moderation-success" role="status">Les points ont été mis à jour.</p><?php endif; ?>
                    <?php if ($pointsError !== ''): ?><p class="login-error" role="alert"><?= htmlspecialchars($pointsError, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
                    <?php if ($isOwner): ?><p class="ranking-owner-note">Owner : saisis un nombre positif ou négatif et un motif pour ajuster le total d’un étudiant. Chaque ajustement est conservé.</p><?php endif; ?>
                    <?php if ($rankingRows === []): ?>
                        <p class="empty-state">Aucun compte étudiant actif à classer.</p>
                    <?php else: ?>
                        <ol class="leaderboard-list">
                            <?php foreach ($rankingRows as $rank => $member): ?>
                                <li class="leaderboard-row">
                                    <span class="leaderboard-rank"><?= str_pad((string) ($rank + 1), 2, '0', STR_PAD_LEFT) ?></span>
                                    <span class="leaderboard-name"><?= htmlspecialchars($member['full_name'], ENT_QUOTES, 'UTF-8') ?></span>
                                    <strong class="leaderboard-points"><?= (int) $member['points'] ?> <span>pts</span></strong>
                                    <?php if ($isOwner): ?>
                                        <form class="points-adjust-form" method="post" action="index.php?view=classement">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="user_id" value="<?= (int) $member['id'] ?>">
                                            <label class="visually-hidden" for="points-delta-<?= (int) $member['id'] ?>">Ajustement des points pour <?= htmlspecialchars($member['full_name'], ENT_QUOTES, 'UTF-8') ?></label>
                                            <input id="points-delta-<?= (int) $member['id'] ?>" name="points_delta" type="number" min="-10000" max="10000" step="1" placeholder="± points" required>
                                            <label class="visually-hidden" for="points-reason-<?= (int) $member['id'] ?>">Motif de l’ajustement pour <?= htmlspecialchars($member['full_name'], ENT_QUOTES, 'UTF-8') ?></label>
                                            <input id="points-reason-<?= (int) $member['id'] ?>" name="reason" type="text" maxlength="255" placeholder="Motif obligatoire" required>
                                            <button type="submit" name="adjust_member_points" value="1">Appliquer</button>
                                        </form>
                                    <?php endif; ?>
                                </li>
                            <?php endforeach; ?>
                        </ol>
                    <?php endif; ?>
                </section>
                <?php endif; ?>

                <section class="view" id="view-shop" aria-labelledby="shop-title" hidden>
                    <div class="page-heading"><div><p class="eyebrow">BOUTIQUE DU CAMPUS</p><h1 id="shop-title">Shop<span class="title-dot">.</span></h1><p class="subheading">La boutique étudiante se prépare.</p></div><span class="appointment-mark">▣</span></div>
                    <div class="shop-construction" role="status"><span class="shop-construction-mark">▣</span><div><p class="eyebrow">BDE · IPSSI</p><h2>En construction</h2><p>La boutique arrive bientôt.</p></div></div>
                </section>

                <section class="view" id="view-rendezvous" aria-labelledby="appointment-title" hidden>
                    <div class="page-heading"><div><p class="eyebrow">ON EST LÀ POUR TOI</p><h1 id="appointment-title">On en parle ?<span class="title-dot">.</span></h1><p class="subheading">Choisis un créneau avec un membre du BDE.</p></div><span class="appointment-mark">↗</span></div>
                    <?php if ($user['role'] === 'etudiant'): ?>
                        <div class="contact-strip"><span class="contact-icon">✳</span><p><strong>Un sujet qui te tient à cœur ?</strong><br>Choisis un créneau, ta demande sera envoyée au BDE pour confirmation.</p></div>
                        <?php if (isset($_GET['appointment'])): ?><p class="moderation-success" role="status">Ta demande a été envoyée au BDE.</p><?php endif; ?>
                        <?php if ($appointmentError !== ''): ?><p class="login-error" role="alert"><?= htmlspecialchars($appointmentError, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
                        <form id="appointment-form" class="appointment-form" method="post" action="index.php?view=rendezvous">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                            <label for="appointment-topic">De quoi souhaites-tu parler ?</label>
                            <select id="appointment-topic" name="topic" required><option value="" disabled selected>Choisir un sujet</option><option>Proposer un événement</option><option>Vie associative</option><option>Bien-être et écoute</option><option>Cyber & données</option><option>Autre sujet</option></select>
                            <label for="appointment-person">Avec qui ?</label>
                            <select id="appointment-person" name="assigned_to"><option value="">Premier membre disponible</option><?php foreach ($moderators as $moderator): ?><option value="<?= (int) $moderator['id'] ?>"><?= htmlspecialchars($moderator['full_name'], ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select>
                            <div class="form-row"><div><label for="appointment-date">Une date qui t’arrange</label><input id="appointment-date" name="date" type="date" required></div><div><label for="appointment-time">Horaire</label><input id="appointment-time" name="time" type="time" required></div></div>
                            <label for="appointment-note">Un mot pour nous <span>(facultatif)</span></label><textarea id="appointment-note" name="message" rows="3" maxlength="600" placeholder="Quelques détails pour préparer notre échange…"></textarea>
                            <button class="primary-button" type="submit" name="create_appointment" value="1">Demander ce rendez-vous <span>→</span></button>
                        </form>
                        <div class="section-heading request-heading"><div><p class="eyebrow">À SUIVRE</p><h2>Mes demandes</h2></div></div>
                        <div id="appointment-requests" class="request-list">
                            <?php if ($appointmentRows === []): ?><p class="empty-state">Aucune demande pour le moment.</p><?php endif; ?>
                            <?php foreach ($appointmentRows as $appointment): ?>
                                <article class="request-card"><strong><?= htmlspecialchars($appointment['topic'], ENT_QUOTES, 'UTF-8') ?></strong><p><?= htmlspecialchars((new DateTimeImmutable($appointment['starts_at']))->format('d/m/Y à H:i'), ENT_QUOTES, 'UTF-8') ?><?php if ($appointment['assignee_name']): ?> · <?= htmlspecialchars($appointment['assignee_name'], ENT_QUOTES, 'UTF-8') ?><?php endif; ?></p><?php if ($appointment['message']): ?><p><?= htmlspecialchars($appointment['message'], ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?><span class="request-status"><?= htmlspecialchars($appointment['status'], ENT_QUOTES, 'UTF-8') ?></span></article>
                            <?php endforeach; ?>
                        </div>
                    <?php elseif ($isModerator): ?>
                        <div class="contact-strip"><span class="contact-icon">✳</span><p><strong>Les demandes reçues sont dans la modération.</strong><br>Ouvre l’onglet Rendez-vous pour les confirmer ou les annuler.</p></div>
                        <button class="primary-button" type="button" data-view="moderation" data-admin-tab-target="appointments">Voir les demandes <span>→</span></button>
                    <?php else: ?>
                        <p class="empty-state">Connecte-toi avec un compte étudiant pour demander un rendez-vous.</p>
                    <?php endif; ?>
                </section>

                <?php if ($hasProfile): ?>
                    <section class="view" id="view-messages" aria-labelledby="messages-title" hidden>
                        <div class="page-heading"><div><p class="eyebrow">MESSAGERIE BDE</p><h1 id="messages-title">Messages<span class="title-dot">.</span></h1><p class="subheading">Échange en direct avec l’équipe et les membres.</p></div><span class="news-mark">✉</span></div>
                        <div class="chat-app" id="chat-app">
                            <aside class="chat-sidebar" aria-label="Contacts">
                                <div class="chat-sidebar-head"><strong>Conversations</strong><label class="visually-hidden" for="chat-contact-select">Nouveau contact</label><select id="chat-contact-select" aria-label="Choisir un membre pour démarrer une conversation"><option value="">Nouveau message…</option></select></div>
                                <div id="chat-contact-list" class="chat-contact-list"></div>
                            </aside>
                            <section class="chat-thread" aria-label="Conversation">
                                <header id="chat-thread-header" class="chat-thread-header"><span class="chat-avatar">B</span><div><strong>Le BDE</strong><span>Choisis un contact pour démarrer</span></div></header>
                                <div id="chat-messages" class="chat-messages" aria-live="polite"><p class="chat-empty">Tes conversations apparaîtront ici.</p></div>
                                <form id="chat-form" class="chat-compose" hidden>
                                    <label class="visually-hidden" for="chat-message-input">Écrire un message</label>
                                    <textarea id="chat-message-input" name="body" rows="1" maxlength="2000" placeholder="Écris un message…" required></textarea>
                                    <button type="submit" aria-label="Envoyer le message" title="Envoyer">➤</button>
                                </form>
                            </section>
                        </div>
                    </section>
                <?php endif; ?>

                <section class="view" id="view-veille" aria-labelledby="news-title" hidden>
                    <div class="page-heading"><div><p class="eyebrow">COMPRENDRE LE NUMÉRIQUE</p><h1>Cyber & data<span class="title-dot">.</span></h1><p class="subheading">Des repères fiables pour ta vie connectée.</p></div><span class="news-mark">⌁</span></div>
                    <div class="news-intro"><span class="news-spark">✳</span><div><strong>Articles récents de L’Usine Digitale</strong><p>La recherche interroge le flux d’actualités en direct et n’affiche que les contenus publiés par L’Usine Digitale.</p></div></div>
                    <form id="news-search-form" class="news-search" role="search">
                        <label class="visually-hidden" for="news-search-input">Rechercher dans les articles de L’Usine Digitale</label>
                        <input id="news-search-input" name="q" type="search" maxlength="100" placeholder="Ex. rançongiciel, données personnelles, IA…">
                        <button type="submit">Rechercher <span>⌕</span></button>
                    </form>
                    <div class="news-tabs" role="tablist" aria-label="Catégories de veille"><button class="news-tab is-active" type="button" role="tab" aria-selected="true" data-news-filter="all">À la une</button><button class="news-tab" type="button" role="tab" aria-selected="false" data-news-filter="cyber">Cybersécurité</button><button class="news-tab" type="button" role="tab" aria-selected="false" data-news-filter="data">Data</button></div>
                    <p id="news-updated" class="news-updated" aria-live="polite"></p>
                    <p id="news-status" class="news-status" role="status" aria-live="polite">Recherche des articles récents…</p>
                    <div id="news-list" class="news-list"></div>
                    <div class="source-note"><span>i</span><p>Résultats fournis par Google Actualités, filtrés sur le domaine de L’Usine Digitale. La page éditeur s’ouvre au clic ; les résultats dépendent de la disponibilité du flux externe.</p></div>
                </section>

                <?php if ($isModerator): ?>
                    <section class="view" id="view-moderation" aria-labelledby="moderation-title" hidden>
                        <div class="page-heading"><div><p class="eyebrow">ESPACE ÉQUIPE</p><h1 id="moderation-title">Modération<span class="title-dot">.</span></h1><p class="subheading">Crée et publie les prochains événements.</p></div><span class="appointment-mark">＋</span></div>
                        <nav class="moderation-tabs" role="tablist" aria-label="Sections de modération">
                            <button class="moderation-tab is-active" type="button" role="tab" aria-selected="true" data-admin-tab="events">Événements</button>
                            <button class="moderation-tab" type="button" role="tab" aria-selected="false" data-admin-tab="appointments">Rendez-vous <span><?= count(array_filter($appointmentRows, static fn (array $appointment): bool => $appointment['status'] === 'demande')) ?></span></button>
                            <button class="moderation-tab" type="button" data-view="messages">Messages</button>
                            <button class="moderation-tab" type="button" role="tab" aria-selected="false" data-admin-tab="media">Photos</button>
                            <?php if ($isOwner): ?><button class="moderation-tab" type="button" role="tab" aria-selected="false" data-admin-tab="accounts">Comptes</button><?php endif; ?>
                        </nav>

                        <div class="moderation-panel is-active" data-admin-panel="events">
                            <?php if (isset($_GET['created'])): ?><p class="moderation-success" role="status">Événement enregistré.</p><?php endif; ?>
                            <?php if (isset($_GET['deleted'])): ?><p class="moderation-success" role="status">Événement supprimé.</p><?php endif; ?>
                            <?php if ($eventError !== ''): ?><p class="login-error" role="alert"><?= htmlspecialchars($eventError, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
                            <form class="moderation-form" method="post" action="index.php?view=moderation&tab=events">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                                <label for="event-title">Titre de l’événement</label><input id="event-title" name="title" maxlength="160" required>
                                <label for="event-description">Description</label><textarea id="event-description" name="description" rows="4" maxlength="5000" required></textarea>
                                <div class="form-row"><div><label for="event-category">Catégorie</label><select id="event-category" name="category" required><option value="campus">Vie du campus</option><option value="soiree">Soirée</option><option value="atelier">Atelier</option><option value="sport">Sport</option></select></div><div><label for="event-status">Publication</label><select id="event-status" name="status"><option value="publie" selected>Publier maintenant</option><option value="brouillon">Garder en brouillon</option></select></div></div>
                                <div class="form-row"><div><label for="event-start">Début</label><input id="event-start" name="starts_at" type="datetime-local" required></div><div><label for="event-end">Fin <span>(facultatif)</span></label><input id="event-end" name="ends_at" type="datetime-local"></div></div>
                                <label for="event-location">Lieu</label><input id="event-location" name="location" maxlength="160" required>
                                <div class="form-row"><div><label for="event-capacity">Places <span>(facultatif)</span></label><input id="event-capacity" name="capacity" type="number" min="1" max="10000"></div><div><label for="event-points">Points après présence</label><input id="event-points" name="points" type="number" min="0" max="100" value="0" required></div></div>
                                <button class="primary-button" type="submit" name="create_event" value="1">Enregistrer l’événement <span>→</span></button>
                            </form>
                            <div class="section-heading"><div><p class="eyebrow">GESTION</p><h2>Événements</h2></div></div>
                            <div class="moderation-filters" role="group" aria-label="Filtrer les événements par catégorie">
                                <button class="filter-chip is-selected" type="button" data-event-category="all" aria-pressed="true">Toutes</button>
                                <button class="filter-chip" type="button" data-event-category="campus" aria-pressed="false">Campus</button>
                                <button class="filter-chip" type="button" data-event-category="soiree" aria-pressed="false">Soirées</button>
                                <button class="filter-chip" type="button" data-event-category="atelier" aria-pressed="false">Ateliers</button>
                                <button class="filter-chip" type="button" data-event-category="sport" aria-pressed="false">Sport</button>
                            </div>
                            <div class="moderation-events">
                                <?php if ($moderationRows === []): ?>
                                    <p class="empty-state">Aucun événement enregistré pour le moment.</p>
                                <?php else: ?>
                                    <?php foreach ($moderationRows as $event): ?>
                                        <article class="moderation-event" data-event-category="<?= htmlspecialchars($event['category'], ENT_QUOTES, 'UTF-8') ?>">
                                            <div><strong><?= htmlspecialchars($event['title'], ENT_QUOTES, 'UTF-8') ?></strong><span><?= htmlspecialchars((new DateTimeImmutable($event['starts_at']))->format('d/m/Y H:i'), ENT_QUOTES, 'UTF-8') ?></span></div>
                                            <span class="request-status status-<?= htmlspecialchars($event['status'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($event['status'], ENT_QUOTES, 'UTF-8') ?></span>
                                            <form class="event-status-form" method="post" action="index.php?view=moderation&tab=events">
                                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="event_id" value="<?= (int) $event['id'] ?>"><input type="hidden" name="update_event_status" value="1">
                                                <?php if ($event['status'] !== 'publie'): ?><button type="submit" name="status" value="publie" formaction="index.php?view=moderation&tab=events" aria-label="Publier <?= htmlspecialchars($event['title'], ENT_QUOTES, 'UTF-8') ?>">Publier</button><?php endif; ?>
                                                <?php if ($event['status'] === 'publie'): ?><button type="submit" name="status" value="brouillon" aria-label="Retirer <?= htmlspecialchars($event['title'], ENT_QUOTES, 'UTF-8') ?> de l’agenda">Dépublier</button><?php endif; ?>
                                                <?php if ($event['status'] !== 'annule'): ?><button type="submit" name="status" value="annule" aria-label="Annuler <?= htmlspecialchars($event['title'], ENT_QUOTES, 'UTF-8') ?>">Annuler</button><?php endif; ?>
                                            </form>
                                            <form class="event-delete-form" method="post" action="index.php?view=moderation&tab=events">
                                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                                                <input type="hidden" name="event_id" value="<?= (int) $event['id'] ?>">
                                                <button type="submit" name="delete_event" value="1" aria-label="Supprimer définitivement <?= htmlspecialchars($event['title'], ENT_QUOTES, 'UTF-8') ?>">Supprimer</button>
                                            </form>
                                        </article>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="moderation-panel" data-admin-panel="appointments" hidden>
                            <div class="moderation-filters" role="group" aria-label="Filtrer les rendez-vous">
                                <button class="filter-chip is-selected" type="button" data-appointment-filter="all" aria-pressed="true">Tous</button>
                                <button class="filter-chip" type="button" data-appointment-filter="demande" aria-pressed="false">À traiter</button>
                                <button class="filter-chip" type="button" data-appointment-filter="confirme" aria-pressed="false">Confirmés</button>
                                <button class="filter-chip" type="button" data-appointment-filter="annule" aria-pressed="false">Annulés</button>
                            </div>
                            <div class="moderation-events">
                                <?php if ($appointmentRows === []): ?><p class="empty-state">Aucune demande de rendez-vous.</p><?php endif; ?>
                                <?php foreach ($appointmentRows as $appointment): ?>
                                    <article class="moderation-appointment" data-appointment-status="<?= htmlspecialchars($appointment['status'], ENT_QUOTES, 'UTF-8') ?>">
                                        <div><strong><?= htmlspecialchars($appointment['topic'], ENT_QUOTES, 'UTF-8') ?></strong><span><?= htmlspecialchars($appointment['requester_name'], ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars((new DateTimeImmutable($appointment['starts_at']))->format('d/m/Y à H:i'), ENT_QUOTES, 'UTF-8') ?></span><?php if ($appointment['message']): ?><p><?= htmlspecialchars($appointment['message'], ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?></div>
                                        <span class="request-status"><?= htmlspecialchars($appointment['status'], ENT_QUOTES, 'UTF-8') ?></span>
                                        <?php if ($appointment['status'] === 'demande'): ?>
                                            <form class="event-status-form" method="post" action="index.php?view=moderation&tab=appointments"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="appointment_id" value="<?= (int) $appointment['id'] ?>"><button type="submit" name="update_appointment_status" value="confirme">Confirmer</button><button type="submit" name="update_appointment_status" value="annule">Annuler</button></form>
                                        <?php endif; ?>
                                    </article>
                                <?php endforeach; ?>
                            </div>
                        </div>

                        <div class="moderation-panel" data-admin-panel="media" hidden>
                            <?php if (isset($_GET['uploaded'])): ?><p class="moderation-success" role="status">Photo ajoutée à l’événement.</p><?php endif; ?>
                            <?php if ($mediaError !== ''): ?><p class="login-error" role="alert"><?= htmlspecialchars($mediaError, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
                            <form class="moderation-form media-upload-form" method="post" action="index.php?view=moderation&tab=media" enctype="multipart/form-data">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                                <label for="media-event">Associer à un événement</label><select id="media-event" name="event_id" required><?php foreach ($moderationRows as $event): ?><option value="<?= (int) $event['id'] ?>"><?= htmlspecialchars($event['title'], ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select>
                                <label for="event-image">Photo JPEG, PNG ou WebP · 5 Mo max.</label><input id="event-image" name="event_image" type="file" accept="image/jpeg,image/png,image/webp" required>
                                <label for="media-alt">Description de la photo</label><input id="media-alt" name="alt_text" maxlength="200" required placeholder="Décris la photo pour les lecteurs d’écran">
                                <button class="primary-button" type="submit" name="upload_event_media" value="1">Ajouter la photo <span>↑</span></button>
                            </form>
                            <div class="media-gallery">
                                <?php foreach ($mediaRows as $media): ?><figure><img src="<?= htmlspecialchars($media['file_path'], ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($media['alt_text'], ENT_QUOTES, 'UTF-8') ?>" loading="lazy"><figcaption><?= htmlspecialchars($media['event_title'], ENT_QUOTES, 'UTF-8') ?></figcaption></figure><?php endforeach; ?>
                                <?php if ($mediaRows === []): ?><p class="empty-state">Aucune photo ajoutée.</p><?php endif; ?>
                            </div>
                        </div>

                        <?php if ($isOwner): ?>
                            <div class="moderation-panel" data-admin-panel="accounts" hidden>
                                <div class="contact-strip"><span class="contact-icon">♙</span><p><strong>Gestion des accès élèves.</strong><br>Un élève admin peut gérer les événements, les rendez-vous, les messages et les photos. Seul le owner peut modifier ces rôles.</p></div>
                                <?php if ($accountError !== ''): ?><p class="login-error" role="alert"><?= htmlspecialchars($accountError, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
                                <div class="moderation-events">
                                    <?php if ($accountRows === []): ?><p class="empty-state">Aucun compte étudiant à afficher.</p><?php endif; ?>
                                    <?php foreach ($accountRows as $account): ?>
                                        <article class="moderation-account">
                                            <div><strong><?= htmlspecialchars($account['first_name'] . ' ' . $account['last_name'], ENT_QUOTES, 'UTF-8') ?></strong><span><?= htmlspecialchars($account['email'], ENT_QUOTES, 'UTF-8') ?></span></div>
                                            <span class="request-status"><?= $account['role'] === 'eleve_admin' ? 'Élève admin' : 'Étudiant' ?></span>
                                            <form class="event-status-form" method="post" action="index.php?view=moderation&tab=accounts">
                                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="user_id" value="<?= (int) $account['id'] ?>">
                                                <?php if ($account['role'] === 'etudiant'): ?><button type="submit" name="target_role" value="eleve_admin">Promouvoir élève admin</button><?php else: ?><button type="submit" name="target_role" value="etudiant">Retirer le rôle admin</button><?php endif; ?>
                                                <input type="hidden" name="change_account_role" value="1">
                                            </form>
                                        </article>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        <?php endif; ?>
                    </section>
                <?php endif; ?>
            </main>

            <nav class="bottom-nav" aria-label="Navigation mobile">
                <button class="bottom-link is-active" type="button" data-view="agenda" aria-current="page"><span class="bottom-icon">▦</span><span>Agenda</span></button>
                <?php if ($hasProfile): ?><button class="bottom-link" type="button" data-view="profil"><span class="bottom-icon">◉</span><span>Profil</span></button><?php endif; ?>
                <?php if ($hasProfile): ?><button class="bottom-link" type="button" data-view="classement"><span class="bottom-icon">#</span><span>Classement</span></button><?php endif; ?>
                <button class="bottom-link" type="button" data-view="shop"><span class="bottom-icon">▣</span><span>Shop</span></button>
                <button class="bottom-link" type="button" data-view="rendezvous"><span class="bottom-icon">↗</span><span>Rendez-vous</span></button>
                <button class="bottom-link" type="button" data-view="veille"><span class="bottom-icon">⌁</span><span>Veille</span></button>
                <?php if ($hasProfile): ?><button class="bottom-link" type="button" data-view="messages"><span class="bottom-icon">✉</span><span>Messages</span></button><?php endif; ?>
                <?php if ($isModerator): ?>
                    <button class="bottom-link" type="button" data-view="moderation"><span class="bottom-icon">＋</span><span>Modération</span></button>
                <?php endif; ?>
            </nav>
        </div>
    </div>
    <div id="toast" class="toast" role="status" aria-live="polite"></div>
    <script>
        window.BDE_EVENTS = <?= json_encode($publicEvents, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
        window.BDE_INITIAL_VIEW = <?= json_encode($initialView, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
        window.BDE_INITIAL_ADMIN_TAB = <?= json_encode($initialAdminTab, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
        window.BDE_ROLE = <?= json_encode($user['role'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
        window.BDE_USER_ID = <?= json_encode((int) ($user['id'] ?? 0)) ?>;
        window.BDE_CSRF = <?= json_encode($csrfToken, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
    </script>
</body>
</html>