<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/auth.php';
startBdeSession();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function chatResponse(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function chatConversationFor(PDO $pdo, int $conversationId, int $userId): bool
{
    $statement = $pdo->prepare(
        'SELECT id FROM chat_conversations
         WHERE id = :conversation_id AND (member_one_id = :member_one OR member_two_id = :member_two)'
    );
    $statement->execute([
        'conversation_id' => $conversationId,
        'member_one' => $userId,
        'member_two' => $userId,
    ]);
    return $statement->fetchColumn() !== false;
}

$user = currentBdeUser();
if ($user === null || $user['role'] === 'invite' || empty($user['id'])) {
    chatResponse(401, ['error' => 'Connecte-toi avec un compte étudiant ou modérateur.']);
}

try {
    $pdo = bdeDatabase();
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $action = (string) ($_GET['action'] ?? 'contacts');
        if ($action === 'contacts') {
            $statement = $pdo->prepare(
                'SELECT users.id AS user_id, users.full_name, roles.code AS role,
                        chat_conversations.id AS conversation_id
                 FROM users
                 INNER JOIN roles ON roles.id = users.role_id
                 LEFT JOIN chat_conversations
                    ON chat_conversations.member_one_id = LEAST(:current_one, users.id)
                   AND chat_conversations.member_two_id = GREATEST(:current_two, users.id)
                 WHERE users.id <> :current_user AND users.is_active = 1
                 ORDER BY users.full_name ASC
                 LIMIT 100'
            );
            $statement->execute([
                'current_one' => $user['id'],
                'current_two' => $user['id'],
                'current_user' => $user['id'],
            ]);
            chatResponse(200, ['contacts' => $statement->fetchAll()]);
        }

        if ($action === 'messages') {
            $conversationId = filter_var($_GET['conversation_id'] ?? null, FILTER_VALIDATE_INT);
            $afterId = filter_var($_GET['after_id'] ?? 0, FILTER_VALIDATE_INT);
            if (!$conversationId || $afterId === false || !chatConversationFor($pdo, $conversationId, (int) $user['id'])) {
                chatResponse(404, ['error' => 'Conversation introuvable.']);
            }
            $statement = $pdo->prepare(
                'SELECT chat_messages.id, chat_messages.sender_id, chat_messages.body,
                        chat_messages.sent_at, users.full_name AS sender_name
                 FROM chat_messages
                 INNER JOIN users ON users.id = chat_messages.sender_id
                 WHERE chat_messages.conversation_id = :conversation_id AND chat_messages.id > :after_id
                 ORDER BY chat_messages.id ASC
                 LIMIT 100'
            );
            $statement->execute(['conversation_id' => $conversationId, 'after_id' => $afterId]);
            chatResponse(200, ['messages' => $statement->fetchAll()]);
        }

        chatResponse(400, ['error' => 'Action de messagerie inconnue.']);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        chatResponse(405, ['error' => 'Méthode non autorisée.']);
    }

    if (!verifyCsrfToken($_SERVER['HTTP_X_BDE_CSRF'] ?? null)) {
        chatResponse(403, ['error' => 'Jeton de sécurité invalide. Recharge la page.']);
    }

    $payload = json_decode(file_get_contents('php://input'), true);
    if (!is_array($payload)) {
        chatResponse(400, ['error' => 'Corps de requête invalide.']);
    }

    if (($payload['action'] ?? '') === 'start') {
        $contactId = filter_var($payload['contact_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$contactId || $contactId === (int) $user['id']) {
            chatResponse(400, ['error' => 'Choisis un contact valide.']);
        }
        $statement = $pdo->prepare('SELECT id, full_name FROM users WHERE id = :id AND is_active = 1');
        $statement->execute(['id' => $contactId]);
        $contact = $statement->fetch();
        if ($contact === false) {
            chatResponse(404, ['error' => 'Ce contact n’existe plus.']);
        }

        $memberOne = min((int) $user['id'], (int) $contact['id']);
        $memberTwo = max((int) $user['id'], (int) $contact['id']);
        $statement = $pdo->prepare(
            'INSERT INTO chat_conversations (member_one_id, member_two_id)
             VALUES (:member_one, :member_two)
             ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)'
        );
        $statement->execute(['member_one' => $memberOne, 'member_two' => $memberTwo]);
        $conversationId = (int) $pdo->lastInsertId();
        chatResponse(200, [
            'conversation_id' => $conversationId,
            'contact_id' => (int) $contact['id'],
            'contact_name' => $contact['full_name'],
        ]);
    }

    if (($payload['action'] ?? '') === 'send') {
        $conversationId = filter_var($payload['conversation_id'] ?? null, FILTER_VALIDATE_INT);
        $body = trim((string) ($payload['body'] ?? ''));
        $bodyLength = function_exists('mb_strlen') ? mb_strlen($body, 'UTF-8') : strlen($body);
        if (!$conversationId || $body === '' || $bodyLength > 2000) {
            chatResponse(400, ['error' => 'Le message doit contenir entre 1 et 2 000 caractères.']);
        }
        if (!chatConversationFor($pdo, $conversationId, (int) $user['id'])) {
            chatResponse(404, ['error' => 'Conversation introuvable.']);
        }
        $statement = $pdo->prepare(
            'INSERT INTO chat_messages (conversation_id, sender_id, body)
             VALUES (:conversation_id, :sender_id, :body)'
        );
        $statement->execute([
            'conversation_id' => $conversationId,
            'sender_id' => $user['id'],
            'body' => $body,
        ]);
        chatResponse(201, ['message_id' => (int) $pdo->lastInsertId()]);
    }

    chatResponse(400, ['error' => 'Action de messagerie inconnue.']);
} catch (Throwable $exception) {
    error_log($exception->getMessage());
    chatResponse(500, ['error' => 'Le chat est momentanément indisponible.']);
}