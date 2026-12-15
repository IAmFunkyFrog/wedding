<?php

// 1. Загружаем конфигурацию из db.conf
$configPath = __DIR__ . '/db.conf';
if (!is_readable($configPath)) {
    http_response_code(500);
    exit('Ошибка: файл db.conf не найден.');
}

$rawConfig = parse_ini_file($configPath, false, INI_SCANNER_RAW);
if ($rawConfig === false) {
    http_response_code(500);
    exit('Ошибка чтения db.conf.');
}

$dbConfig = array_map(static function ($val) {
    return trim((string)$val, " \t\n\r\0\x0B\"'");
}, $rawConfig);

// 2. Проверяем секретный ключ из URL (?key=...)
$expectedKey = $dbConfig['export_key'] ?? '';
$providedKey = $_GET['key'] ?? '';

if ($expectedKey !== '' && !hash_equals($expectedKey, $providedKey)) {
    http_response_code(403);
    exit('Доступ запрещён. Укажите правильный параметр ?key= в адресной строке.');
}

// 3. Подключаемся к БД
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

try {
    $pdo = new PDO($dsn, $dbConfig['user'] ?? 'root', $dbConfig['pass'] ?? '', $options);

    // Получаем всех гостей вместе с номером и временем общей заявки
    $sql = "
        SELECT 
            g.id AS guest_id,
            g.submission_id,
            g.guest_name,
            g.presence,
            g.drinks,
            s.created_at
        FROM `rsvp_guests` g
        INNER JOIN `rsvp_submissions` s ON g.submission_id = s.id
        ORDER BY s.created_at ASC, g.id ASC
    ";

    $stmt = $pdo->query($sql);
    $rows = $stmt->fetchAll();

} catch (Throwable $e) {
    http_response_code(500);
    exit('Ошибка подключения или запроса к базе данных.');
}

// 4. Отдаём файл на скачивание
$filename = 'wedding_guests_' . date('Y-m-d_H-i') . '.csv';

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Pragma: no-cache');
header('Expires: 0');

$output = fopen('php://output', 'w');

// Добавляем UTF-8 BOM, чтобы Excel корректно распознавал кириллицу
fwrite($output, "\xEF\xBB\xBF");

// Заголовки столбцов (разделитель — точка с запятой для корректного открытия в Excel)
fputcsv($output, [
    '№ гостя',
    '№ анкеты (семья/пара)',
    'Имя и Фамилия',
    'Присутствие',
    'Напитки',
    'Дата и время ответа'
], ';');

// Записываем строки
foreach ($rows as $row) {
    fputcsv($output, [
        $row['guest_id'],
        $row['submission_id'],
        $row['guest_name'],
        $row['presence'],
        $row['drinks'] ?? 'Не указано',
        $row['created_at'],
    ], ';');
}

fclose($output);
exit;
