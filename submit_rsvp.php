<?php
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'Метод не поддерживается'], JSON_UNESCAPED_UNICODE);
    exit;
}

// Путь к текстовому .conf файлу
$configPath = __DIR__ . '/db.conf';
if (!is_readable($configPath)) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Не найден или недоступен файл db.conf'], JSON_UNESCAPED_UNICODE);
    exit;
}

$rawConfig = parse_ini_file($configPath, false, INI_SCANNER_RAW);
if ($rawConfig === false) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Ошибка чтения db.conf'], JSON_UNESCAPED_UNICODE);
    exit;
}

// Очищаем значения от лишних пробелов и кавычек
$dbConfig = array_map(static function ($val) {
    return trim((string)$val, " \t\n\r\0\x0B\"'");
}, $rawConfig);

$dsn = sprintf(
    'mysql:host=%s;port=%d;dbname=%s;charset=%s',
    $dbConfig['host'] ?? 'localhost',
    (int)($dbConfig['port'] ?? 3306),
    $dbConfig['db'] ?? '',
    $dbConfig['charset'] ?? 'utf8mb4'
);

$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

$rawGuests = $_POST['guests'] ?? [];

if (!is_array($rawGuests) || empty($rawGuests)) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Данные анкеты не переданы'], JSON_UNESCAPED_UNICODE);
    exit;
}

$validGuests = [];
foreach ($rawGuests as $guest) {
    $name     = trim((string)($guest['name'] ?? ''));
    $presence = trim((string)($guest['presence'] ?? ''));
    $drinks   = trim((string)($guest['drinks'] ?? ''));

    if ($name === '') {
        continue;
    }

    if ($presence === '') {
        http_response_code(400);
        echo json_encode([
            'status'  => 'error',
            'message' => "Укажите, сможет ли присутствовать гость: {$name}"
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $validGuests[] = [
        'name'     => $name,
        'presence' => $presence,
        'drinks'   => $drinks !== '' ? $drinks : null,
    ];
}

if (empty($validGuests)) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Пожалуйста, заполните Имя и Фамилию'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $pdo = new PDO($dsn, $dbConfig['user'] ?? 'root', $dbConfig['pass'] ?? '', $options);
    $pdo->beginTransaction();

    $stmtSub = $pdo->prepare("INSERT INTO `rsvp_submissions` (`ip_address`) VALUES (:ip)");
    $stmtSub->execute([
        ':ip' => $_SERVER['REMOTE_ADDR'] ?? null,
    ]);
    $submissionId = (int)$pdo->lastInsertId();

    $stmtGuest = $pdo->prepare(
        "INSERT INTO `rsvp_guests` (`submission_id`, `guest_name`, `presence`, `drinks`)
         VALUES (:submission_id, :guest_name, :presence, :drinks)"
    );

    foreach ($validGuests as $g) {
        $stmtGuest->execute([
            ':submission_id' => $submissionId,
            ':guest_name'    => $g['name'],
            ':presence'      => $g['presence'],
            ':drinks'        => $g['drinks'],
        ]);
    }

    $pdo->commit();

    echo json_encode([
        'status'  => 'success',
        'message' => 'Спасибо! Анкета успешно отправлена.'
    ], JSON_UNESCAPED_UNICODE);

} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Ошибка сервера при сохранении в БД'], JSON_UNESCAPED_UNICODE);
}
