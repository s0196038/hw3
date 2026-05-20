<?php
// admin.php - административная панель
require_once 'config.php';

// --- HTTP-авторизация (логин/пароль из таблицы admins) ---
$auth_ok = false;
if (!empty($_SERVER['PHP_AUTH_USER']) && !empty($_SERVER['PHP_AUTH_PW'])) {
    $login = $_SERVER['PHP_AUTH_USER'];
    $pass_md5 = md5($_SERVER['PHP_AUTH_PW']);
    
    $db = getDB();
    $stmt = $db->prepare("SELECT id FROM admins WHERE login = :login AND password_hash = :hash");
    $stmt->execute([':login' => $login, ':hash' => $pass_md5]);
    if ($stmt->fetch()) {
        $auth_ok = true;
    }
}

if (!$auth_ok) {
    header('HTTP/1.1 401 Unauthorized');
    header('WWW-Authenticate: Basic realm="Admin Panel"');
    echo '<h1>401 Требуется авторизация администратора</h1>';
    exit();
}

// --- Обработка действий (удаление, редактирование) ---
$db = getDB();
$message = '';

// Удаление пользователя и всех его данных
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_user_id'])) {
    $user_id = (int)$_POST['delete_user_id'];
    
    try {
        // Начинаем транзакцию для гарантии полного удаления
        $db->beginTransaction();
        
        // 1. Сначала находим application_id пользователя (если есть)
        $stmt = $db->prepare("SELECT id FROM applications WHERE user_id = ?");
        $stmt->execute([$user_id]);
        $app = $stmt->fetch();
        
        if ($app) {
            $app_id = $app['id'];
            
            // 2. Удаляем связи с языками программирования (таблица application_languages)
            $stmt = $db->prepare("DELETE FROM application_languages WHERE application_id = ?");
            $stmt->execute([$app_id]);
        }
        
        // 3. Удаляем заявку (таблица applications) - благодаря ON DELETE CASCADE 
        //    это можно не делать отдельно, но для явности оставим
        $stmt = $db->prepare("DELETE FROM applications WHERE user_id = ?");
        $stmt->execute([$user_id]);
        
        // 4. Удаляем пользователя (таблица users)
        //    Благодаря ON DELETE CASCADE в foreign key applications.user_id -> users.id
        //    связанные записи в applications удалятся автоматически,
        //    но мы уже удалили их для надежности
        $stmt = $db->prepare("DELETE FROM users WHERE id = ?");
        $stmt->execute([$user_id]);
        
        // Фиксируем транзакцию
        $db->commit();
        
        $message = "Пользователь #$user_id и все его данные полностью удалены из базы.";
        
    } catch (PDOException $e) {
        // Откатываем транзакцию при ошибке
        $db->rollBack();
        $message = "Ошибка при удалении пользователя #$user_id: " . $e->getMessage();
    }
}

// Редактирование заявки (обновление данных в таблице applications)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_application_id'])) {
    $app_id = (int)$_POST['edit_application_id'];
    $fio = trim($_POST['fio']);
    $phone = trim($_POST['phone']);
    $email = trim($_POST['email']);
    $birthdate = $_POST['birthdate'];
    $gender = $_POST['gender'];
    $bio = trim($_POST['bio']);
    $contract_agreed = isset($_POST['contract_agreed']) ? 1 : 0;
    
    try {
        $db->beginTransaction();
        
        // Обновляем заявку
        $stmt = $db->prepare("
            UPDATE applications 
            SET fio = :fio, phone = :phone, email = :email, 
                birthdate = :birthdate, gender = :gender, 
                bio = :bio, contract_agreed = :contract_agreed
            WHERE id = :app_id
        ");
        $stmt->execute([
            ':fio' => $fio,
            ':phone' => $phone,
            ':email' => $email,
            ':birthdate' => $birthdate,
            ':gender' => $gender,
            ':bio' => $bio,
            ':contract_agreed' => $contract_agreed,
            ':app_id' => $app_id
        ]);
        
        // Обновляем языки программирования (сначала удаляем старые, потом вставляем новые)
        $delLang = $db->prepare("DELETE FROM application_languages WHERE application_id = ?");
        $delLang->execute([$app_id]);
        
        if (!empty($_POST['languages'])) {
            $insLang = $db->prepare("
                INSERT INTO application_languages (application_id, language_id)
                SELECT ?, id FROM programming_languages WHERE name = ?
            ");
            foreach ($_POST['languages'] as $lang) {
                $insLang->execute([$app_id, $lang]);
            }
        }
        
        $db->commit();
        $message = "Заявка #$app_id успешно отредактирована.";
        
    } catch (PDOException $e) {
        $db->rollBack();
        $message = "Ошибка при редактировании заявки #$app_id: " . $e->getMessage();
    }
}

// --- Получение данных для отображения ---
// 1. Список всех пользователей с их заявками
$users_stmt = $db->query("
    SELECT u.id as user_id, u.login, u.created_at,
           a.id as app_id, a.fio, a.phone, a.email, a.birthdate, a.gender, a.bio, a.contract_agreed
    FROM users u
    LEFT JOIN applications a ON u.id = a.user_id
    ORDER BY u.id DESC
");
$users = $users_stmt->fetchAll();

// 2. Для каждого пользователя - его любимые языки
$user_languages = [];
$lang_stmt = $db->prepare("
    SELECT pl.name 
    FROM application_languages al
    JOIN programming_languages pl ON al.language_id = pl.id
    WHERE al.application_id = ?
");
foreach ($users as $user) {
    if ($user['app_id']) {
        $lang_stmt->execute([$user['app_id']]);
        $user_languages[$user['app_id']] = $lang_stmt->fetchAll(PDO::FETCH_COLUMN);
    }
}

// 3. Статистика по языкам программирования (сколько пользователей любят каждый язык)
$stats_stmt = $db->query("
    SELECT pl.name, COUNT(al.application_id) as cnt
    FROM programming_languages pl
    LEFT JOIN application_languages al ON pl.id = al.language_id
    GROUP BY pl.id
    ORDER BY cnt DESC
");
$lang_stats = $stats_stmt->fetchAll();

// Функция для безопасного обрезания строки без mb_substr
function safe_substr($str, $length = 80) {
    if (!$str) return '—';
    $escaped = htmlspecialchars($str, ENT_QUOTES, 'UTF-8');
    if (mb_strlen($escaped) <= $length) return $escaped;
    return mb_substr($escaped, 0, $length) . '...';
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <title>Панель администратора</title>
    <style>
        * { box-sizing: border-box; }
        body {
            font-family: 'Segoe UI', Arial, sans-serif;
            background: #d1e9f2;
            padding: 20px;
            margin: 0;
        }
        .container {
            max-width: 100%;
            overflow-x: auto;
            background: white;
            padding: 20px;
            border-radius: 8px;
        }
        h1 { color: #1a5f7a; border-bottom: 3px solid #2c8bb3; padding-bottom: 10px; }
        h2 { color: #2c8bb3; margin-top: 30px; }
        table {
            width: 100%;
            min-width: 1200px;
            border-collapse: collapse;
            margin: 20px 0;
            font-size: 13px;
        }
        th, td {
            border: 1px solid #cde0e8;
            padding: 8px 6px;
            vertical-align: top;
            text-align: left;
        }
        th {
            background: #d9edf7;
            color: #0a4c63;
            position: sticky;
            top: 0;
            font-weight: 600;
        }
        .message {
            background: #d4edda;
            color: #155724;
            padding: 12px;
            border-radius: 6px;
            margin: 15px 0;
        }
        .error-message {
            background: #f2dede;
            color: #a94442;
            padding: 12px;
            border-radius: 6px;
            margin: 15px 0;
        }
        .delete-btn, .edit-btn {
            display: inline-block;
            padding: 4px 10px;
            border: none;
            border-radius: 4px;
            cursor: pointer;
            font-size: 12px;
            margin: 2px;
        }
        .delete-btn { background: #d9534f; color: white; }
        .edit-btn { background: #1a5f7a; color: white; }
        .delete-btn:hover { background: #c9302c; }
        .edit-btn:hover { background: #0e3d52; }
        .stats {
            display: flex;
            flex-wrap: wrap;
            gap: 15px;
            margin: 20px 0;
        }
        .stat-card {
            background: #f8f9fa;
            padding: 10px 18px;
            border: 1px solid #b8d9e8;
            border-radius: 6px;
        }
        .edit-form {
            background: #fef7e0;
            padding: 15px;
            margin-top: 20px;
            border-radius: 8px;
            display: none;
            border: 1px solid #1a5f7a;
        }
        .edit-form input, .edit-form textarea, .edit-form select {
            width: 100%;
            padding: 6px;
            margin: 5px 0 10px;
            border: 1px solid #2c8bb3;
            border-radius: 4px;
        }
        .edit-form button { 
            background: #2c8bb3; 
            color: white; 
            border: none; 
            padding: 8px 16px; 
            cursor: pointer;
            border-radius: 4px;
            margin-right: 10px;
        }
        .edit-form button:hover { background: #1a6f91; }
        .inline-form { display: inline; }
        .contract-yes { color: #1a5f7a; font-weight: bold; }
        .contract-no { color: #d9534f; }
        .bio-cell { max-width: 200px; word-wrap: break-word; }
    </style>
    <script>
        function toggleEdit(formId) {
            var form = document.getElementById(formId);
            if (form.style.display === 'none' || form.style.display === '') {
                form.style.display = 'block';
            } else {
                form.style.display = 'none';
            }
        }
    </script>
</head>
<body>
<div class="container">
    <h1>Панель администратора</h1>
    <p>Вы авторизованы как <strong><?= htmlspecialchars($_SERVER['PHP_AUTH_USER']) ?></strong></p>
    
    <?php if ($message): ?>
        <?php if (strpos($message, 'Ошибка') === false): ?>
            <div class="message"><?= htmlspecialchars($message) ?></div>
        <?php else: ?>
            <div class="error-message"><?= htmlspecialchars($message) ?></div>
        <?php endif; ?>
    <?php endif; ?>
    
    <h2>Статистика по языкам программирования</h2>
    <div class="stats">
        <?php foreach ($lang_stats as $stat): ?>
            <div class="stat-card">
                <strong><?= htmlspecialchars($stat['name'], ENT_QUOTES, 'UTF-8') ?></strong>: <?= (int)$stat['cnt'] ?> пользователей
            </div>
        <?php endforeach; ?>
    </div>
    
    <h2>Все пользователи и их данные</h2>
    <div style="overflow-x: auto;">
    <table>
        <thead>
            <tr>
                <th>ID</th>
                <th>Логин</th>
                <th>ФИО</th>
                <th>Телефон</th>
                <th>Email</th>
                <th>Дата рожд.</th>
                <th>Пол</th>
                <th>Языки</th>
                <th>Биография</th>
                <th>Контракт</th>
                <th>Действия</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($users as $user): ?>
            <?php $app_id = $user['app_id']; ?>
            <tr>
                <td><?= htmlspecialchars($user['user_id'], ENT_QUOTES, 'UTF-8') ?></td>
                <td><?= htmlspecialchars($user['login'], ENT_QUOTES, 'UTF-8') ?></td>
                <td><?= htmlspecialchars($user['fio'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
                <td><?= htmlspecialchars($user['phone'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
                <td><?= htmlspecialchars($user['email'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
                <td><?= htmlspecialchars($user['birthdate'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
                <td><?= htmlspecialchars(($user['gender'] == 'male') ? 'Мужской' : (($user['gender'] == 'female') ? 'Женский' : '—'), ENT_QUOTES, 'UTF-8') ?></td>
                <td style="max-width: 150px;">
                    <?php 
                    if ($app_id && isset($user_languages[$app_id]) && !empty($user_languages[$app_id])) {
                        echo htmlspecialchars(implode(', ', $user_languages[$app_id]), ENT_QUOTES, 'UTF-8');
                    } else {
                        echo '—';
                    }
                    ?>
                </td>
                <td class="bio-cell">
                    <?= safe_substr($user['bio'] ?? '', 80) ?>
                </td>
                <td>
                    <?php 
                    if (isset($user['contract_agreed']) && $user['contract_agreed']) {
                        echo '<span class="contract-yes">Да</span>';
                    } else {
                        echo '<span class="contract-no">Нет</span>';
                    }
                    ?>
                </td>
                <td>
                    <?php if ($app_id): ?>
                        <button class="edit-btn" onclick="toggleEdit('edit-<?= $app_id ?>')">Ред.</button>
                        <form class="inline-form" method="post" onsubmit="return confirm('Удалить пользователя и все его данные? Это действие нельзя отменить.')">
                            <input type="hidden" name="delete_user_id" value="<?= $user['user_id'] ?>">
                            <button type="submit" class="delete-btn">Удалить</button>
                        </form>
                    <?php else: ?>
                        <form class="inline-form" method="post" onsubmit="return confirm('Удалить пользователя без заявки?')">
                            <input type="hidden" name="delete_user_id" value="<?= $user['user_id'] ?>">
                            <button type="submit" class="delete-btn">Удалить</button>
                        </form>
                    <?php endif; ?>
                </td>
            </tr>
            <?php if ($app_id): ?>
            <tr>
                <td colspan="11" style="padding: 0;">
                    <div id="edit-<?= $app_id ?>" class="edit-form" style="display: none;">
                        <h4>Редактирование заявки #<?= $app_id ?></h4>
                        <form method="post">
                            <input type="hidden" name="edit_application_id" value="<?= $app_id ?>">
                            
                            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">
                                <div>
                                    <label>ФИО:</label> 
                                    <input type="text" name="fio" value="<?= htmlspecialchars($user['fio'] ?? '') ?>" required>
                                </div>
                                <div>
                                    <label>Телефон:</label> 
                                    <input type="text" name="phone" value="<?= htmlspecialchars($user['phone'] ?? '') ?>" required>
                                </div>
                                <div>
                                    <label>Email:</label> 
                                    <input type="email" name="email" value="<?= htmlspecialchars($user['email'] ?? '') ?>" required>
                                </div>
                                <div>
                                    <label>Дата рождения:</label> 
                                    <input type="date" name="birthdate" value="<?= $user['birthdate'] ?? '' ?>" required>
                                </div>
                                <div>
                                    <label>Пол:</label>
                                    <select name="gender">
                                        <option value="male" <?= ($user['gender'] == 'male') ? 'selected' : '' ?>>Мужской</option>
                                        <option value="female" <?= ($user['gender'] == 'female') ? 'selected' : '' ?>>Женский</option>
                                    </select>
                                </div>
                                <div>
                                    <label>Языки программирования (Ctrl+Выбор):</label>
                                    <select name="languages[]" multiple size="4">
                                        <?php
                                        $all_langs = $db->query("SELECT name FROM programming_languages ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
                                        $current_langs = $user_languages[$app_id] ?? [];
                                        foreach ($all_langs as $lang):
                                            $selected = in_array($lang, $current_langs) ? 'selected' : '';
                                        ?>
                                            <option value="<?= htmlspecialchars($lang) ?>" <?= $selected ?>><?= htmlspecialchars($lang) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>
                            
                            <label>Биография:</label> 
                            <textarea name="bio" rows="3" required><?= htmlspecialchars($user['bio'] ?? '') ?></textarea>
                            
                            <label>
                                <input type="checkbox" name="contract_agreed" value="1" <?= ($user['contract_agreed'] ?? 0) ? 'checked' : '' ?>> 
                                С контрактом ознакомлен
                            </label>
                            
                            <div style="margin-top: 15px;">
                                <button type="submit">Сохранить изменения</button>
                                <button type="button" onclick="toggleEdit('edit-<?= $app_id ?>')">Отмена</button>
                            </div>
                        </form>
                    </div>
                </td>
            </tr>
            <?php endif; ?>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>
</body>
</html>