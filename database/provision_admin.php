<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/config.php';

try {
    $pdo->beginTransaction();
    $legacyHash = '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi';
    $legacyStmt = $pdo->prepare(
        'SELECT id, username, password_hash FROM admin_users
         WHERE password_hash = ? OR username = ? LIMIT 1 FOR UPDATE'
    );
    $legacyStmt->execute([$legacyHash, 'admin']);
    $legacyAdmin = $legacyStmt->fetch(PDO::FETCH_ASSOC);
    $isLegacyDefault = false;
    if ($legacyAdmin) {
        $isLegacyDefault = hash_equals($legacyHash, (string) $legacyAdmin['password_hash']);
        if (!$isLegacyDefault && $legacyAdmin['username'] === 'admin') {
            $isLegacyDefault = password_verify('admin123', $legacyAdmin['password_hash']);
        }
    }

    $newPassword = bin2hex(random_bytes(32));
    $newPasswordHash = password_hash($newPassword, PASSWORD_DEFAULT);
    if (!is_string($newPasswordHash)) {
        throw new RuntimeException('Unable to generate an administrator password hash.');
    }

    if ($isLegacyDefault) {
        $updateStmt = $pdo->prepare('UPDATE admin_users SET password_hash = ? WHERE id = ?');
        $updateStmt->execute([$newPasswordHash, $legacyAdmin['id']]);
        $username = $legacyAdmin['username'];
        $action = 'Replaced the known default password';
    } else {
        $count = (int) $pdo->query('SELECT COUNT(*) FROM admin_users')->fetchColumn();
        if ($count > 0) {
            $pdo->rollBack();
            fwrite(STDOUT, "No known default administrator found; existing administrator accounts were left unchanged.\n");
            exit(0);
        }

        $username = 'admin';
        $insertStmt = $pdo->prepare(
            'INSERT INTO admin_users (username, password_hash, name, email, role)
             VALUES (?, ?, ?, ?, ?)'
        );
        $insertStmt->execute([
            $username,
            $newPasswordHash,
            'System Administrator',
            'admin@localhost',
            'superadmin',
        ]);
        $action = 'Created the initial administrator';
    }

    $pdo->commit();
    fwrite(STDOUT, $action . ". Save this password securely; it is shown only once.\n");
    fwrite(STDOUT, 'Username: ' . $username . "\n");
    fwrite(STDOUT, 'Password: ' . $newPassword . "\n");
} catch (Throwable $error) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'Administrator provisioning failed: ' . $error->getMessage() . "\n");
    exit(1);
}
