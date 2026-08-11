<?php
session_start();
require_once 'allocate.php';
require_once 'mailer.php';

// Chagua aina ya zoezi: forgot password, change password au activation ya account.
$requestedMode = $_GET['mode'] ?? 'forgot';
$mode = in_array($requestedMode, ['change', 'activate'], true) ? $requestedMode : 'forgot';
if ($mode === 'change' && empty($_SESSION['user_id'])) {
    // Change Password inahitaji mtumiaji awe ameingia kwanza.
    header('Location: index.php');
    exit;
}
if (empty($_SESSION['password_csrf'])) $_SESSION['password_csrf'] = bin2hex(random_bytes(32));
// Link ya activation hutambua account kwa email, lakini OTP bado ndiyo uthibitisho.
$activationEmail = strtolower(trim($_GET['email'] ?? ''));
if ($mode === 'activate' && filter_var($activationEmail, FILTER_VALIDATE_EMAIL) && empty($_SESSION['otp_user_id'])) {
    $activationStmt = $pdo->prepare("SELECT id FROM users WHERE email = ? AND status = 'active' LIMIT 1");
    $activationStmt->execute([$activationEmail]);
    $activationUserId = (int)$activationStmt->fetchColumn();
    if ($activationUserId) {
        $_SESSION['otp_user_id'] = $activationUserId;
        $_SESSION['otp_purpose'] = 'activate';
        $_SESSION['otp_notice'] = 'Enter the OTP sent to ' . preg_replace('/(^.).*(@.*$)/', '$1***$2', $activationEmail) . '.';
    }
}
$message = '';
$error = '';
$step = !empty($_SESSION['otp_user_id']) && ($_SESSION['otp_purpose'] ?? '') === $mode ? 'verify' : 'request';

function otpRedirect($mode) {
    // Redirect huzuia form kutumwa tena mtumiaji akifanya refresh.
    header('Location: password_reset.php?mode=' . urlencode($mode));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Kataa request isiyo na CSRF token sahihi kabla ya kushughulikia OTP/password.
    if (!hash_equals($_SESSION['password_csrf'] ?? '', $_POST['csrf_token'] ?? '')) {
        $error = 'Invalid request. Refresh the page and try again.';
    } else {
        $action = $_POST['action'] ?? '';
        if ($action === 'send_otp') {
            // Tafuta account active kwa session au email kulingana na aina ya zoezi.
            if ($mode === 'change') {
                $stmt = $pdo->prepare("SELECT id, email, full_name FROM users WHERE id = ? AND status = 'active' LIMIT 1");
                $stmt->execute([$_SESSION['user_id']]);
            } else {
                // Zuia mtumiaji kuomba OTP zaidi ya mara tatu ndani ya dakika 15.
                $email = strtolower(trim($_POST['email'] ?? ''));
                $stmt = $pdo->prepare("SELECT id, email, full_name FROM users WHERE email = ? AND status = 'active' LIMIT 1");
                $stmt->execute([$email]);
            }
            $user = $stmt->fetch();
            if (!$user || empty($user['email'])) {
                $error = $mode === 'change'
                    ? 'Your account does not have a valid email address. Ask the administrator to add one.'
                    : 'No active account with that email address was found.';
            } else {
                $rate = $pdo->prepare("SELECT COUNT(*) FROM password_otps WHERE user_id = ? AND created_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)");
                $rate->execute([$user['id']]);
                if ((int)$rate->fetchColumn() >= 3) {
                    $error = 'Too many OTP requests. Wait 15 minutes and try again.';
                } else {
                    $otp = (string)random_int(100000, 999999);
                    // Batilisha OTP za zamani na hifadhi hash ya OTP mpya kwa dakika 10.
                    $pdo->prepare("UPDATE password_otps SET used_at = NOW() WHERE user_id = ? AND purpose = ? AND used_at IS NULL")->execute([$user['id'], $mode]);
                    $insert = $pdo->prepare("INSERT INTO password_otps (user_id, purpose, otp_hash, expires_at) VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 10 MINUTE))");
                    $insert->execute([$user['id'], $mode, password_hash($otp, PASSWORD_DEFAULT)]);
                    $body = '<div style="font-family:Arial,sans-serif;max-width:520px">'
                        . '<h2>Password verification code</h2><p>Hello ' . htmlspecialchars($user['full_name']) . ',</p>'
                        . '<p>Use this OTP to ' . ($mode === 'activate' ? 'activate your account and set' : ($mode === 'change' ? 'change' : 'reset')) . ' your password:</p>'
                        . '<p style="font-size:32px;font-weight:bold;letter-spacing:8px">' . $otp . '</p>'
                        . '<p>This code expires in 10 minutes. If you did not request it, ignore this email.</p></div>';
                    try {
                        // Tuma OTP; ikishindikana, ibatilishwe ili isitumiwe bila email.
                        if (!sendSystemEmail($user['email'], 'Your password OTP', $body)) {
                            throw new RuntimeException('SMTP is not configured.');
                        }
                        $_SESSION['otp_user_id'] = (int)$user['id'];
                        $_SESSION['otp_purpose'] = $mode;
                        $_SESSION['otp_notice'] = 'OTP sent to ' . preg_replace('/(^.).*(@.*$)/', '$1***$2', $user['email']) . '.';
                        otpRedirect($mode);
                    } catch (Throwable $e) {
                        $pdo->prepare("UPDATE password_otps SET used_at = NOW() WHERE id = ?")->execute([$pdo->lastInsertId()]);
                        $error = 'OTP could not be sent. Check the SMTP settings in the .env file.';
                    }
                }
            }
        } elseif ($action === 'reset_password') {
            // Thibitisha OTP na password mpya kabla ya kusasisha account.
            $step = 'verify';
            $userId = (int)($_SESSION['otp_user_id'] ?? 0);
            $otp = preg_replace('/\D/', '', $_POST['otp'] ?? '');
            $password = $_POST['new_password'] ?? '';
            $confirm = $_POST['confirm_password'] ?? '';
            if (strlen($password) < 8 || $password !== $confirm) {
                $error = 'Passwords must match and contain at least 8 characters.';
            } else {
                $stmt = $pdo->prepare("SELECT * FROM password_otps WHERE user_id = ? AND purpose = ? AND used_at IS NULL ORDER BY id DESC LIMIT 1");
                $stmt->execute([$userId, $mode]);
                $record = $stmt->fetch();
                if (!$record || strtotime($record['expires_at']) < time() || (int)$record['attempts'] >= 5) {
                    $error = 'The OTP has expired or has too many failed attempts. Request a new one.';
                } elseif (!password_verify($otp, $record['otp_hash'])) {
                    // Hesabu jaribio lililofeli; majaribio matano hufunga OTP hiyo.
                    $pdo->prepare("UPDATE password_otps SET attempts = attempts + 1 WHERE id = ?")->execute([$record['id']]);
                    $error = 'The OTP is incorrect.';
                } else {
                    // Badilisha password na batilisha OTP zote ndani ya transaction moja.
                    $pdo->beginTransaction();
                    $pdo->prepare("UPDATE users SET password = ? WHERE id = ?")->execute([password_hash($password, PASSWORD_DEFAULT), $userId]);
                    $pdo->prepare("UPDATE password_otps SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL")->execute([$userId]);
                    $pdo->commit();
                    $_SESSION = [];
                    session_regenerate_id(true);
                    $_SESSION['flash'] = ['type' => 'success', 'message' => 'Password changed successfully. You can now sign in.'];
                    header('Location: index.php');
                    exit;
                }
            }
        } elseif ($action === 'restart') {
            unset($_SESSION['otp_user_id'], $_SESSION['otp_purpose'], $_SESSION['otp_notice']);
            otpRedirect($mode);
        }
    }
}
$notice = $_SESSION['otp_notice'] ?? '';
?>
<!-- Ukurasa huu hutumika kwa activation, forgot password na change password. -->
<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Password Recovery</title><script src="https://cdn.tailwindcss.com"></script></head>
<body class="min-h-screen bg-slate-100 flex items-center justify-center p-4"><div class="w-full max-w-md bg-white border border-slate-200 rounded-lg shadow-sm p-6 space-y-4">
<div><p class="text-xs font-bold uppercase tracking-wider text-slate-500">Secure Portal</p><h1 class="text-xl font-bold"><?php echo $mode === 'activate' ? 'Activate Account' : ($mode === 'change' ? 'Change Password' : 'Forgot Password'); ?></h1><p class="text-xs text-slate-500 mt-1">A six-digit OTP is used to verify the account email.</p></div>
<?php if ($error): ?><div class="text-sm text-red-700 bg-red-50 border border-red-200 rounded p-3"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>
<?php if ($notice): ?><div class="text-sm text-emerald-700 bg-emerald-50 border border-emerald-200 rounded p-3"><?php echo htmlspecialchars($notice); ?></div><?php endif; ?>
<?php if ($step === 'request'): ?><form method="POST" class="space-y-4"><input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['password_csrf']); ?>"><input type="hidden" name="action" value="send_otp">
<?php if ($mode !== 'change'): ?><label class="block text-xs font-bold text-slate-600">Account email<input name="email" type="email" required autocomplete="email" class="mt-1 w-full border border-slate-300 rounded px-3 py-2 text-sm"></label><?php endif; ?>
<button class="w-full bg-slate-900 text-white font-bold rounded py-2.5 text-sm">Send OTP</button></form>
<?php else: ?><form method="POST" class="space-y-4"><input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['password_csrf']); ?>"><input type="hidden" name="action" value="reset_password">
<input name="otp" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required placeholder="6-digit OTP" class="w-full border border-slate-300 rounded px-3 py-2 text-sm tracking-widest">
<input name="new_password" type="password" minlength="8" required autocomplete="new-password" placeholder="New password (8+ characters)" class="w-full border border-slate-300 rounded px-3 py-2 text-sm">
<input name="confirm_password" type="password" minlength="8" required autocomplete="new-password" placeholder="Confirm new password" class="w-full border border-slate-300 rounded px-3 py-2 text-sm">
<button class="w-full bg-slate-900 text-white font-bold rounded py-2.5 text-sm">Verify OTP & Save Password</button></form>
<form method="POST"><input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['password_csrf']); ?>"><input type="hidden" name="action" value="restart"><button class="w-full text-xs font-bold text-blue-700 py-2">Request another OTP</button></form><?php endif; ?>
<a href="index.php" class="block text-center text-xs font-bold text-slate-600">Back to <?php echo $mode === 'change' ? 'system' : 'login'; ?></a></div></body></html>
