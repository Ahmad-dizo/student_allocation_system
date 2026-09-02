<?php
// Faili hii hutumika ndani ya index.php pekee, si kufunguliwa moja kwa moja.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    header('Location: index.php?users=1');
    exit;
}
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
require_once 'db.php';
require_once 'allocate.php';
require_once 'mailer.php';

if (empty($_SESSION['user_id'])) {
    // Mgeni ambaye haja-login arudishwe kwenye ukurasa wa kuingia.
    header('Location: index.php');
    exit;
}

$stmt = $pdo->prepare("SELECT id, full_name, role, status FROM users WHERE id = ? LIMIT 1");
$stmt->execute([$_SESSION['user_id']]);
$currentUser = $stmt->fetch();
if (!$currentUser || $currentUser['status'] !== 'active') {
    session_destroy();
    header('Location: index.php');
    exit;
}
if ($currentUser['role'] !== 'super_admin') {
    // User management ni ruhusa ya Super Admin pekee.
    header('Location: index.php');
    exit;
}

function userCsrfToken() {
    // Tengeneza token ya kuzuia forms kutumwa kutoka website nyingine.
    if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf_token'];
}

function userFlashRedirect($message, $type = 'success', $destination = 'index.php?users=1') {
    // Hifadhi ujumbe kwenye session kisha redirect bila kurudia POST.
    $_SESSION['flash'] = ['message' => $message, 'type' => $type];
    header('Location: ' . $destination);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Shughulikia create, block, delete na transfer baada ya CSRF verification.
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        die('Invalid security token. Refresh the page and try again.');
    }
    $action = $_POST['user_action'] ?? '';
    if ($action === 'create') {
        // Unda account kwa email, tengeneza OTP na utume activation link.
        $fullName = trim($_POST['full_name'] ?? '');
        $email = strtolower(trim($_POST['email'] ?? ''));
        $username = strtolower(trim($_POST['username'] ?? ''));
        if ($fullName === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || !preg_match('/^[a-z0-9._-]{3,50}$/', $username)) {
            userFlashRedirect('Enter a valid name, email address, and username.', 'error');
        }
        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, status, created_by) VALUES (?, ?, ?, ?, 'academic', 'active', ?)");
            $stmt->execute([$username, $email, password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT), $fullName, $_SESSION['user_id']]);
            $newUserId = (int)$pdo->lastInsertId();
            $otp = (string)random_int(100000, 999999);
            $pdo->prepare("INSERT INTO password_otps (user_id, purpose, otp_hash, expires_at) VALUES (?, 'activate', ?, DATE_ADD(NOW(), INTERVAL 10 MINUTE))")
                ->execute([$newUserId, password_hash($otp, PASSWORD_DEFAULT)]);
            $activationUrl = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost')
                . rtrim(str_replace('\\', '/', dirname($_SERVER['PHP_SELF'] ?? '/')), '/')
                . '/password_reset.php?mode=activate&email=' . rawurlencode($email);
            $body = '<div style="font-family:Arial,sans-serif;max-width:520px"><h2>Your account is ready</h2>'
                . '<p>Hello ' . htmlspecialchars($fullName) . ', your Student Allocation account has been created.</p>'
                . '<p>Your OTP is:</p><p style="font-size:32px;font-weight:bold;letter-spacing:8px">' . $otp . '</p>'
                . '<p><a href="' . htmlspecialchars($activationUrl) . '">Open the account activation page</a> and create your password. The OTP expires in 10 minutes.</p></div>';
            if (!sendSystemEmail($email, 'Activate your Student Allocation account', $body)) {
                throw new RuntimeException('SMTP is not configured.');
            }
            $pdo->commit();
            userFlashRedirect('Account created and an activation OTP was sent to ' . $email . '.');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $duplicate = $e instanceof PDOException && (string)$e->getCode() === '23000';
            userFlashRedirect($duplicate ? 'That username or email is already registered.' : 'The account was not created because the activation email could not be sent. Check SMTP settings.', 'error');
        }
    }

    $targetId = (int)($_POST['user_id'] ?? 0);
    if ($targetId === (int)$_SESSION['user_id']) userFlashRedirect('You cannot change your own account here.', 'error');
    $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
    $stmt->execute([$targetId]);
    $target = $stmt->fetch();
    if (!$target) userFlashRedirect('User was not found.', 'error');

    if ($action === 'toggle_status') {
        // Badilisha account kati ya active na blocked.
        $status = ($target['status'] ?? 'active') === 'active' ? 'blocked' : 'active';
        $pdo->prepare("UPDATE users SET status = ? WHERE id = ?")->execute([$status, $targetId]);
        userFlashRedirect('User status updated.');
    }
    if ($action === 'delete') {
        // Futa user; OTP zake hufutwa moja kwa moja kwa foreign key cascade.
        $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$targetId]);
        userFlashRedirect('User deleted.');
    }
    if ($action === 'transfer_super_admin') {
        // Hamisha umiliki wa Super Admin ndani ya database transaction.
        try {
            $pdo->beginTransaction();
            $pdo->exec("UPDATE users SET role = 'admin' WHERE role = 'super_admin'");
            $pdo->prepare("UPDATE users SET role = 'super_admin', status = 'active' WHERE id = ?")->execute([$targetId]);
            $pdo->commit();
            $_SESSION['user_role'] = 'admin';
            userFlashRedirect('Super Admin ownership transferred to ' . $target['full_name'] . '. Your account is now a regular Admin.', 'success', 'index.php');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            userFlashRedirect('The Super Admin transfer could not be completed.', 'error');
        }
    }
}

$flash = $flash ?? ($_SESSION['flash'] ?? null);
unset($_SESSION['flash']);
$users = $pdo->query("SELECT u.*, creator.full_name AS creator_name FROM users u LEFT JOIN users creator ON creator.id = u.created_by ORDER BY u.id DESC")->fetchAll();
?>
<!-- Ukurasa wa Super Admin wa kuunda na kusimamia accounts za mfumo. -->
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>User Management</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="styles.css">
</head>
<body class="bg-slate-100 text-slate-900 min-h-screen">
    <header class="bg-slate-900 text-white">
        <div class="max-w-7xl mx-auto px-4 py-4 flex flex-col md:flex-row md:items-center justify-between gap-4">
            <div class="flex items-center gap-3">
                <div class="bg-slate-800 p-2.5 rounded-xl border border-slate-700 text-2xl shadow-inner">
                    👑
                </div>
                <div>
                    <div class="flex items-center gap-2">
                        <p class="text-xs uppercase tracking-wider text-slate-400 font-bold">Administration</p>
                        <span class="px-2 py-0.5 text-[10px] font-black bg-amber-400 text-slate-950 rounded uppercase tracking-wider">Super Admin</span>
                    </div>
                    <h1 class="text-lg font-extrabold text-white">Welcome, <?php echo htmlspecialchars($_SESSION['user_name'] ?? 'Super Admin'); ?>!</h1>
                </div>
            </div>
            <div class="flex items-center gap-2">
                <a href="index.php" class="text-xs bg-white text-slate-900 px-3 py-2 rounded font-bold">Back to Allocation</a>
                <a href="index.php?logout=1" onclick="event.preventDefault(); showConfirm('Are you sure you want to log out of the system?', () => window.location.href='index.php?logout=1', 'Log Out')" class="text-xs bg-red-600 hover:bg-red-700 text-white px-3 py-2 rounded font-bold">Logout</a>
            </div>
        </div>
    </header>
    <main class="max-w-7xl mx-auto px-4 py-6 space-y-6">
        <!-- Welcome Administrator Section -->
        <div class="bg-white border border-slate-200 rounded-lg p-4 sm:p-5 flex flex-col sm:flex-row sm:items-center justify-between gap-4 shadow-sm">
            <div class="flex items-center gap-3.5">
                <div class="w-12 h-12 rounded-xl bg-slate-900 text-white font-bold text-xl flex items-center justify-center border border-slate-700 shadow-inner">
                    👑
                </div>
                <div>
                    <div class="flex items-center gap-2 flex-wrap">
                        <h2 class="text-lg font-bold text-slate-900">Welcome, <?php echo htmlspecialchars($_SESSION['user_name'] ?? 'Super Admin'); ?>!</h2>
                        <span class="px-2.5 py-0.5 text-xs font-bold bg-amber-100 text-amber-900 border border-amber-300 rounded-full flex items-center gap-1">👑 Super Admin</span>
                    </div>
                    <p class="text-xs text-slate-500 mt-0.5">
                        Administrator Portal • Create academic officer accounts, block/unblock users, or transfer ownership.
                    </p>
                </div>
            </div>
            <div class="text-xs text-slate-600 bg-slate-50 px-3.5 py-2 rounded-lg border border-slate-200 flex items-center gap-2 font-medium w-max">
                <span>Access Level:</span>
                <strong class="text-slate-900">Super Admin / Administrator</strong>
            </div>
        </div>
        <?php if ($flash): $classes = ['success'=>'bg-emerald-50 border-emerald-200 text-emerald-800','warning'=>'bg-amber-50 border-amber-200 text-amber-800','error'=>'bg-red-50 border-red-200 text-red-800']; ?>
            <div class="border rounded p-3 text-sm font-medium <?php echo $classes[$flash['type']] ?? $classes['success']; ?>"><?php echo htmlspecialchars($flash['message']); ?></div>
        <?php endif; ?>
        <section class="grid grid-cols-1 lg:grid-cols-12 gap-6">
            <form method="POST" class="lg:col-span-4 bg-white border border-slate-200 rounded-lg p-5 space-y-4">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(userCsrfToken()); ?>"><input type="hidden" name="user_action" value="create">
                <div><h2 class="font-bold">Add Academic Officer</h2><p class="text-xs text-slate-500 mt-1">The user will receive an OTP by email and create their own password.</p></div>
                <label class="block text-xs font-bold text-slate-600">Full name<input name="full_name" required maxlength="100" class="mt-1 w-full border border-slate-300 rounded px-3 py-2 text-sm font-normal"></label>
                <label class="block text-xs font-bold text-slate-600">Email<input name="email" type="email" required maxlength="190" class="mt-1 w-full border border-slate-300 rounded px-3 py-2 text-sm font-normal"></label>
                <label class="block text-xs font-bold text-slate-600">Username<input name="username" required minlength="3" maxlength="50" pattern="[a-zA-Z0-9._-]+" class="mt-1 w-full border border-slate-300 rounded px-3 py-2 text-sm font-normal"></label>
                <button class="w-full bg-slate-900 text-white rounded py-2.5 text-sm font-bold">Create Account</button>
            </form>
            <section class="lg:col-span-8 bg-white border border-slate-200 rounded-lg overflow-hidden">
                <div class="p-4 border-b border-slate-200"><h2 class="font-bold">System Users</h2><p class="text-xs text-slate-500 mt-1"><?php echo count($users); ?> registered accounts</p></div>
                <div class="overflow-x-auto"><table class="w-full text-xs"><thead class="bg-slate-50 text-slate-500 uppercase"><tr><th class="p-3">User</th><th class="p-3">Role</th><th class="p-3">Status</th><th class="p-3">Added by</th><th class="p-3 text-right">Actions</th></tr></thead><tbody>
                <?php foreach ($users as $user): ?><tr class="border-t border-slate-100">
                    <td class="p-3"><div class="font-bold"><?php echo htmlspecialchars($user['full_name']); ?></div><div class="text-slate-500"><?php echo htmlspecialchars($user['email'] ?: $user['username']); ?></div></td>
                    <td class="p-3 font-bold"><?php echo $user['role']==='super_admin'?'Super Admin':($user['role']==='admin'?'Admin':'Academic Officer'); ?></td>
                    <td class="p-3 font-bold <?php echo $user['status']==='active'?'text-emerald-700':'text-red-700'; ?>"><?php echo ucfirst(htmlspecialchars($user['status'])); ?></td>
                    <td class="p-3 text-slate-500"><?php echo htmlspecialchars($user['creator_name'] ?? 'System'); ?></td>
                    <td class="p-3"><?php if ((int)$user['id']===(int)$_SESSION['user_id']): ?><div class="text-right text-slate-400 font-bold">Current account</div><?php else: ?><div class="flex justify-end flex-wrap gap-2">
                        <form method="POST"><input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(userCsrfToken()); ?>"><input type="hidden" name="user_action" value="toggle_status"><input type="hidden" name="user_id" value="<?php echo (int)$user['id']; ?>"><button class="px-2 py-1.5 rounded border border-slate-300 font-bold"><?php echo $user['status']==='active'?'Block':'Unblock'; ?></button></form>
                        <?php if ($user['role']!=='super_admin'): ?><form method="POST" onsubmit="event.preventDefault(); const form=this; showConfirm('Transfer Super Admin ownership to this user? You will immediately become a regular Admin and lose user-management access.', () => form.submit(), 'Transfer')"><input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(userCsrfToken()); ?>"><input type="hidden" name="user_action" value="transfer_super_admin"><input type="hidden" name="user_id" value="<?php echo (int)$user['id']; ?>"><button class="px-2 py-1.5 rounded border border-amber-300 bg-amber-50 text-amber-800 font-bold">Transfer Super Admin</button></form><?php endif; ?>
                        <form method="POST" onsubmit="event.preventDefault(); const form=this; showConfirm('Delete this user permanently? This action cannot be undone.', () => form.submit(), 'Delete')"><input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(userCsrfToken()); ?>"><input type="hidden" name="user_action" value="delete"><input type="hidden" name="user_id" value="<?php echo (int)$user['id']; ?>"><button class="px-2 py-1.5 rounded border border-red-300 bg-red-50 text-red-700 font-bold">Delete</button></form>
                    </div><?php endif; ?></td>
                </tr><?php endforeach; ?></tbody></table></div>
            </section>
        </section>
    </main>
    <script src="script.js?v=20260810-3"></script>
</body>
</html>
