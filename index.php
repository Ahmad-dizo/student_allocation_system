<?php
session_start();
require_once 'db.php';
require_once 'allocate.php';

// Chukua ujumbe wa muda kutoka session ili uonyeshwe mara moja.
$loginError = '';
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

function isSuperAdmin() {
    // Hakiki role iliyohifadhiwa kwenye session ya mtumiaji.
    return ($_SESSION['user_role'] ?? '') === 'super_admin';
}
if (isset($_GET['logout'])) {
    // Maliza session yote na mrudishe mtumiaji kwenye login.
    session_destroy();
    header('Location: index.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'login') {
    // Ruhusu login kwa username au email na uthibitishe password iliyohash.
    $stmt = $pdo->prepare("SELECT * FROM users WHERE username = ? OR email = ? LIMIT 1");
    $login = trim($_POST['username'] ?? '');
    $stmt->execute([$login, $login]);
    $user = $stmt->fetch();
    $password = trim($_POST['password'] ?? '');
    $validPassword = $user && (password_verify($password, $user['password']) || hash_equals((string)$user['password'], $password));
    if ($user && ($user['status'] ?? 'active') === 'active' && $validPassword) {
        // Boresha password za zamani zilizokuwa plain text ziwe hash salama.
        if (!password_get_info($user['password'])['algo']) {
            $pdo->prepare("UPDATE users SET password = ? WHERE id = ?")->execute([password_hash($password, PASSWORD_DEFAULT), $user['id']]);
        }
        $_SESSION['user_id'] = $user['id'];
        $_SESSION['user_name'] = $user['full_name'];
        $_SESSION['user_role'] = $user['role'];
        header('Location: index.php');
        exit;
    }
    $loginError = 'Invalid username or password.';
}

if (empty($_SESSION['user_id'])):
// Kama hakuna session, onyesha login page pekee na usiende kwenye allocation dashboard.
?>
<!-- Ukurasa wa login kwa mtumiaji ambaye bado hajaingia kwenye mfumo. -->
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="styles.css">
</head>
<body class="min-h-screen bg-slate-100 flex items-center justify-center p-4">
    <form method="POST" class="w-full max-w-sm bg-white border border-slate-200 rounded-lg shadow-sm p-6 space-y-4">
        <input type="hidden" name="action" value="login">
        <div>
            <p class="text-xs font-bold uppercase tracking-wider text-slate-500">Secure Portal</p>
            <h1 class="text-xl font-bold text-slate-900">Stream Allocation Login</h1>
        </div>
        <?php if ($loginError): ?>
            <div class="text-sm text-red-700 bg-red-50 border border-red-200 rounded p-3"><?php echo htmlspecialchars($loginError); ?></div>
        <?php endif; ?>
        <input name="username" required placeholder="Username or email" class="w-full border border-slate-300 rounded px-3 py-2 text-sm">
        <input name="password" type="password" required placeholder="Password" class="w-full border border-slate-300 rounded px-3 py-2 text-sm">
        <button class="w-full bg-slate-900 text-white font-bold rounded py-2.5 text-sm">Login</button>
        <a href="password_reset.php" class="block text-center text-xs font-bold text-blue-700">Forgot password?</a>
    </form>
</body>
</html>
<?php
exit;
endif;

$sessionUserStmt = $pdo->prepare("SELECT id, full_name, role, status FROM users WHERE id = ? LIMIT 1");
// Hakikisha account ya session bado ipo na haijablockiwa.
$sessionUserStmt->execute([$_SESSION['user_id']]);
$sessionUser = $sessionUserStmt->fetch();
if (!$sessionUser || $sessionUser['status'] !== 'active') {
    session_destroy();
    header('Location: index.php');
    exit;
}
$_SESSION['user_name'] = $sessionUser['full_name'];
$_SESSION['user_role'] = $sessionUser['role'];

if (isset($_GET['users']) && isSuperAdmin()) {
    // Fungua user management ndani ya layout ya mfumo kwa Super Admin pekee.
    require 'users.php';
    exit;
}

if (isset($_GET['delete_batch'])) {
    // Futa file batch pamoja na allocation records zake.
    $batch = trim($_GET['delete_batch']);
    $stmt = $pdo->prepare("DELETE FROM allocations WHERE batch_id = ?");
    $stmt->execute([$batch]);
    $stmt = $pdo->prepare("DELETE FROM allocation_files WHERE batch_id = ?");
    $stmt->execute([$batch]);
    header('Location: index.php?saved=1');
    exit;
}

function loadBatchRows($batchId) {
    // Pakia wanafunzi wote wa batch moja kwa mpangilio wa exam number.
    global $pdo;
    $stmt = $pdo->prepare("SELECT * FROM allocations WHERE batch_id = ? ORDER BY student_name ASC");
    $stmt->execute([$batchId]);
    return $stmt->fetchAll();
}

function buildStats($rows) {
    // Hesabu takwimu za Division na Stream kwa jinsia.
    $divisions = ['I', 'II', 'III', 'IV', '0', 'ABS'];
    $streams = ['SCIENCE', 'ARTS', 'BUSINESS', 'FAILED'];
    $stats = ['division' => [], 'stream' => []];

    foreach ($divisions as $div) {
        $stats['division'][$div] = ['M' => 0, 'F' => 0, 'total' => 0];
    }
    foreach ($streams as $stream) {
        $stats['stream'][$stream] = ['M' => 0, 'F' => 0, 'total' => 0];
    }

    foreach ($rows as $row) {
        $sex = strtoupper($row['sex'] ?? '') === 'F' ? 'F' : 'M';
        $div = strtoupper(trim($row['division'] ?? ''));
        // ABS ni kundi lake; lisihesabiwe kama Division 0.
        if ($div === 'ABS') {
            $div = 'ABS';
        } elseif (!in_array($div, ['I', 'II', 'III', 'IV', '0'], true)) {
            $div = '0';
        }
        if (!isset($stats['division'][$div])) $stats['division'][$div] = ['M' => 0, 'F' => 0, 'total' => 0];
        $stats['division'][$div][$sex]++;
        $stats['division'][$div]['total']++;

        $stream = strtoupper($row['allocated_stream'] ?? 'FAILED');
        if (!isset($stats['stream'][$stream])) $stats['stream'][$stream] = ['M' => 0, 'F' => 0, 'total' => 0];
        $stats['stream'][$stream][$sex]++;
        $stats['stream'][$stream]['total']++;
    }

    return $stats;
}

if (isset($_GET['export'], $_GET['batch_id'])) {
    // Tengeneza report ya Excel au printable PDF kwa batch iliyochaguliwa.
    $batch = trim($_GET['batch_id']);
    $rows = loadBatchRows($batch);
    $stmt = $pdo->prepare("SELECT * FROM allocation_files WHERE batch_id = ? LIMIT 1");
    $stmt->execute([$batch]);
    $file = $stmt->fetch();
    $fileName = $file ? $file['file_name'] : 'allocation-report';
    $safeName = preg_replace('/[^A-Za-z0-9_-]/', '_', $fileName);

    if ($_GET['export'] === 'excel') {
        header('Content-Type: application/vnd.ms-excel; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $safeName . '.xls"');
    } else {
        header('Content-Type: text/html; charset=utf-8');
    }
?>
<!-- Report ya batch inayopakuliwa kama Excel au kuchapishwa kuwa PDF. -->
<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title><?php echo htmlspecialchars($fileName); ?></title>
    <link rel="stylesheet" href="styles.css">
</head>
<body>
    <?php if ($_GET['export'] === 'pdf'): ?><button onclick="window.print()">Save as PDF</button><?php endif; ?>
    <h2><?php echo htmlspecialchars($fileName); ?></h2>
    <div class="summary">
        Total: <?php echo (int)($file['student_count'] ?? count($rows)); ?> |
        Science: <?php echo (int)($file['science_count'] ?? 0); ?> |
        Arts: <?php echo (int)($file['arts_count'] ?? 0); ?> |
        Business: <?php echo (int)($file['business_count'] ?? 0); ?>
    </div>
    <?php $stats = buildStats($rows); ?>
    <h3>Division Performance</h3>
    <table>
        <thead><tr><th>Division</th><th>M</th><th>F</th><th>Total</th></tr></thead>
        <tbody>
            <?php foreach ($stats['division'] as $label => $item): if ($item['total'] < 1) continue; ?>
                <tr><td><?php echo htmlspecialchars($label); ?></td><td><?php echo (int)$item['M']; ?></td><td><?php echo (int)$item['F']; ?></td><td><?php echo (int)$item['total']; ?></td></tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <h3>Allocation Summary</h3>
    <table>
        <thead><tr><th>Stream</th><th>M</th><th>F</th><th>Total</th></tr></thead>
        <tbody>
            <?php foreach ($stats['stream'] as $label => $item): if ($item['total'] < 1) continue; ?>
                <tr><td><?php echo htmlspecialchars($label); ?></td><td><?php echo (int)$item['M']; ?></td><td><?php echo (int)$item['F']; ?></td><td><?php echo (int)$item['total']; ?></td></tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <table>
        <thead><tr><th>Exam No.</th><th>Sex</th><th>History</th><th>Geography</th><th>Kiswahili</th><th>English</th><th>Physics</th><th>Chemistry</th><th>Biology</th><th>Math</th><th>Commerce</th><th>Bookkeeping</th><th>Stream</th><th>Combination</th></tr></thead>
        <tbody>
            <?php foreach ($rows as $row): ?>
                <tr>
                    <td><?php echo htmlspecialchars($row['student_name']); ?></td>
                    <td><?php echo htmlspecialchars($row['sex'] ?? ''); ?></td>
                    <td><?php echo displayGrade($row['history_grade'], $row['division']); ?></td>
                    <td><?php echo displayGrade($row['geography_grade'], $row['division']); ?></td>
                    <td><?php echo displayGrade($row['kiswahili_grade'], $row['division']); ?></td>
                    <td><?php echo displayGrade($row['english_grade'], $row['division']); ?></td>
                    <td><?php echo displayGrade($row['physics_grade'], $row['division']); ?></td>
                    <td><?php echo displayGrade($row['chemistry_grade'], $row['division']); ?></td>
                    <td><?php echo displayGrade($row['biology_grade'], $row['division']); ?></td>
                    <td><?php echo displayGrade($row['math_grade'], $row['division']); ?></td>
                    <td><?php echo displayGrade($row['commerce_grade'], $row['division']); ?></td>
                    <td><?php echo displayGrade($row['bookkeeping_grade'], $row['division']); ?></td>
                    <td><?php echo htmlspecialchars($row['allocated_stream']); ?></td>
                    <td><?php echo htmlspecialchars($row['recommended_combination']); ?></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</body>
</html>
<?php
    exit;
}

$files = $pdo->query("SELECT * FROM allocation_files ORDER BY id DESC")->fetchAll();
// Soma orodha ya saved files na batch ambayo mtumiaji ameichagua.
$selectedBatch = trim($_GET['batch_id'] ?? '');
$records = [];
if ($selectedBatch !== '') {
    $records = loadBatchRows($selectedBatch);
}
$showSaved = isset($_GET['saved']) || $selectedBatch !== '';

function displayGrade($grade, $division) {
    // Kwa mwanafunzi ABS usionyeshe grades; wengine waonyeshwe kama zilivyohifadhiwa.
    if ($division === 'ABS') {
        return '';
    }
    return htmlspecialchars($grade);
}
?>
<!-- Dashboard kuu ya allocation, saved files na reports. -->
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Stream Allocation</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://cdn.jsdelivr.net/npm/xlsx@0.18.5/dist/xlsx.full.min.js"></script>
    <link rel="stylesheet" href="styles.css">
</head>
    <header class="bg-slate-900 text-white">
        <div class="max-w-7xl mx-auto px-4 py-4 flex flex-col md:flex-row md:items-center justify-between gap-4">
            <div class="flex items-center gap-3">
                <div class="bg-slate-800 p-2.5 rounded-xl border border-slate-700 text-2xl shadow-inner">
                    🎓
                </div>
                <div>
                    <div class="flex items-center gap-2">
                        <p class="text-xs uppercase tracking-wider text-slate-400 font-bold">
                            <?php echo isSuperAdmin() ? 'Administrator Portal' : 'Academic Officer Portal'; ?>
                        </p>
                        <?php if (isSuperAdmin()): ?>
                            <span class="px-2 py-0.5 text-[10px] font-black bg-amber-400 text-slate-950 rounded uppercase tracking-wider">Super Admin</span>
                        <?php else: ?>
                            <span class="px-2 py-0.5 text-[10px] font-bold bg-slate-800 text-slate-300 rounded uppercase tracking-wider border border-slate-700">Academic Officer</span>
                        <?php endif; ?>
                    </div>
                    <h1 class="text-lg font-extrabold text-white">Welcome, <?php echo htmlspecialchars($_SESSION['user_name'] ?? 'User'); ?>!</h1>
                </div>
            </div>
            <div class="flex items-center flex-wrap gap-2">
                <?php if (isSuperAdmin()): ?>
                    <a href="?users=1" class="text-xs bg-amber-400 text-slate-950 hover:bg-amber-300 px-3 py-2 rounded font-bold">Manage Users</a>
                <?php endif; ?>
                <a href="?saved=1" class="text-xs bg-white text-slate-900 hover:bg-slate-100 px-3 py-2 rounded font-bold">Saved Files</a>
                <a href="password_reset.php?mode=change" class="text-xs bg-slate-700 hover:bg-slate-600 text-white px-3 py-2 rounded font-bold">Change Password</a>
                <a href="?logout=1" onclick="event.preventDefault(); showConfirm('Are you sure you want to log out of the system?', () => window.location.href='?logout=1', 'Log Out')" class="text-xs bg-red-600 hover:bg-red-700 text-white px-3 py-2 rounded font-bold">Logout</a>
            </div>
        </div>
    </header>

    <main class="max-w-7xl mx-auto px-4 py-6 space-y-6">
        <!-- Welcome User Section -->
        <div class="bg-white border border-slate-200 rounded-lg p-4 sm:p-5 flex flex-col sm:flex-row sm:items-center justify-between gap-4 shadow-sm">
            <div class="flex items-center gap-3.5">
                <div class="w-12 h-12 rounded-xl bg-slate-900 text-white font-bold text-xl flex items-center justify-center border border-slate-700 shadow-inner">
                    👋
                </div>
                <div>
                    <div class="flex items-center gap-2 flex-wrap">
                        <h2 class="text-lg font-bold text-slate-900">Welcome, <?php echo htmlspecialchars($_SESSION['user_name'] ?? 'User'); ?>!</h2>
                        <?php if (isSuperAdmin()): ?>
                            <span class="px-2.5 py-0.5 text-xs font-bold bg-amber-100 text-amber-900 border border-amber-300 rounded-full flex items-center gap-1">👑 Super Admin</span>
                        <?php else: ?>
                            <span class="px-2.5 py-0.5 text-xs font-bold bg-blue-100 text-blue-900 border border-blue-200 rounded-full flex items-center gap-1">👤 Academic Officer</span>
                        <?php endif; ?>
                    </div>
                    <p class="text-xs text-slate-500 mt-0.5">
                        <?php echo isSuperAdmin() ? 'Administrator Portal • Full system access & user management enabled.' : 'Academic Officer Portal • Stream allocation engine ready.'; ?>
                    </p>
                </div>
            </div>
            <div class="text-xs text-slate-600 bg-slate-50 px-3.5 py-2 rounded-lg border border-slate-200 flex items-center gap-2 font-medium w-max">
                <span>Account Role:</span>
                <strong class="text-slate-900"><?php echo isSuperAdmin() ? 'Super Admin / Administrator' : 'Academic Officer'; ?></strong>
            </div>
        </div>

        <?php if ($flash): ?>
            <?php $flashClasses = ['success' => 'bg-emerald-50 border-emerald-200 text-emerald-800', 'warning' => 'bg-amber-50 border-amber-200 text-amber-800', 'error' => 'bg-red-50 border-red-200 text-red-800']; ?>
            <div class="border rounded p-3 text-sm font-medium <?php echo $flashClasses[$flash['type']] ?? $flashClasses['success']; ?>">
                <?php echo htmlspecialchars($flash['message']); ?>
            </div>
        <?php endif; ?>

        <?php if (!$showSaved): ?>
        <section class="grid grid-cols-1 lg:grid-cols-12 gap-6">
            <div class="lg:col-span-4 bg-white border border-slate-200 rounded-lg p-5 space-y-4">
                <div>
                    <h2 class="font-bold text-slate-900">Upload Results</h2>
                    <p class="text-xs text-slate-500 mt-1">Upload or paste student results, review the detected exam numbers, then click Allocate.</p>
                </div>
                <input id="file-input" type="file" accept=".csv,.txt,.xlsx,.xls" class="block w-full text-sm border border-slate-300 rounded p-2 bg-white">
                <textarea id="paste-area" rows="7" class="w-full border border-slate-300 rounded p-3 text-xs font-mono" placeholder="Paste CSV or NECTA text here"></textarea>
                <button id="parse-btn" class="w-full bg-white border border-slate-300 rounded py-2.5 text-sm font-bold">Preview</button>
                <button id="allocate-btn" class="w-full bg-slate-900 text-white rounded py-3 text-sm font-bold">Allocate</button>
            </div>

            <div class="lg:col-span-8 bg-white border border-slate-200 rounded-lg overflow-hidden">
                <div class="bg-slate-950 text-white p-4 flex justify-between text-sm font-bold">
                    <span>Uploaded Students</span>
                    <span><span id="student-count">0</span> unique exam numbers</span>
                </div>
                <div class="overflow-x-auto max-h-[560px]">
                    <table class="w-full text-left text-xs">
                        <thead class="bg-slate-50 text-slate-500 uppercase">
                            <tr>
                                <th class="p-3">Exam No.</th>
                                <th class="p-3">Sex</th>
                                <th class="p-3">Points</th>
                                <th class="p-3">Div</th>
                                <th class="p-3">History</th>
                                <th class="p-3">Geography</th>
                                <th class="p-3">Kiswahili</th>
                                <th class="p-3">English</th>
                                <th class="p-3">Physics</th>
                                <th class="p-3">Chemistry</th>
                                <th class="p-3">Biology</th>
                                <th class="p-3">Math</th>
                                <th class="p-3">Commerce</th>
                                <th class="p-3">Bookkeeping</th>
                                <th class="p-3 text-right">Stream</th>
                            </tr>
                        </thead>
                        <tbody id="preview-body"></tbody>
                    </table>
                </div>
            </div>
        </section>
        <?php endif; ?>

        <?php if ($showSaved): ?>
        <section class="bg-white border border-slate-200 rounded-lg overflow-hidden">
            <div class="bg-slate-900 text-white p-4 flex items-center justify-between">
                <div class="text-sm font-bold">Saved Files</div>
                <a href="index.php" class="text-xs bg-slate-800 px-3 py-1.5 rounded">Close</a>
            </div>
            <?php if (count($files) > 0): ?>
                <div class="p-4 bg-slate-50 border-b border-slate-200">
                    <label for="saved-file-search" class="block text-xs font-bold text-slate-600 mb-2">Search school or file</label>
                    <input
                        id="saved-file-search"
                        type="search"
                        autocomplete="off"
                        placeholder="Enter school or file name..."
                        class="w-full border border-slate-300 rounded px-3 py-2.5 text-sm bg-white focus:outline-none focus:ring-2 focus:ring-slate-400"
                    >
                </div>
            <?php endif; ?>
            <div class="divide-y divide-slate-100">
                <?php if (count($files) === 0): ?>
                    <div class="p-4 text-sm text-slate-500">No files saved yet.</div>
                <?php endif; ?>
                <?php foreach ($files as $file): ?>
                    <div
                        class="saved-file-item p-4 <?php echo $selectedBatch === $file['batch_id'] ? 'bg-slate-50' : ''; ?>"
                        data-search="<?php echo htmlspecialchars(strtolower($file['file_name']), ENT_QUOTES, 'UTF-8'); ?>"
                    >
                        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-3">
                            <div>
                                <div class="font-bold text-sm"><?php echo htmlspecialchars($file['file_name']); ?></div>
                                <div class="text-xs text-slate-500 mt-1">
                                    Total <?php echo (int)$file['student_count']; ?> |
                                    Science <?php echo (int)$file['science_count']; ?> |
                                    Arts <?php echo (int)$file['arts_count']; ?> |
                                    Business <?php echo (int)$file['business_count']; ?> |
                                    <?php echo htmlspecialchars($file['created_at']); ?>
                                </div>
                            </div>
                            <div class="flex flex-wrap gap-2">
                                <a class="text-xs font-bold px-3 py-2 rounded bg-slate-900 text-white" href="?batch_id=<?php echo urlencode($file['batch_id']); ?>#selected-file-records">View</a>
                                <a class="text-xs font-bold px-3 py-2 rounded bg-emerald-50 text-emerald-700 border border-emerald-200 inline-flex items-center gap-1.5" href="?export=excel&batch_id=<?php echo urlencode($file['batch_id']); ?>">
                                    <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.25" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12"/><path d="m7 10 5 5 5-5"/><path d="M5 21h14"/></svg>
                                    <span>Excel</span>
                                </a>
                                <a class="text-xs font-bold px-3 py-2 rounded bg-red-50 text-red-700 border border-red-200 inline-flex items-center gap-1.5" href="?export=pdf&batch_id=<?php echo urlencode($file['batch_id']); ?>" target="_blank">
                                    <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.25" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12"/><path d="m7 10 5 5 5-5"/><path d="M5 21h14"/></svg>
                                    <span>PDF</span>
                                </a>
                                <a class="text-xs font-bold px-3 py-2 rounded bg-slate-100 text-slate-700 border border-slate-200 cursor-pointer" onclick="showConfirm('Delete this saved file? This action cannot be undone.', () => window.location.href='?delete_batch=<?php echo urlencode($file['batch_id']); ?>', 'Delete')">Delete</a>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
                <?php if (count($files) > 0): ?>
                    <div id="saved-file-no-results" class="hidden p-6 text-center text-sm text-slate-500">
                        No matching school or file was found.
                    </div>
                <?php endif; ?>
            </div>

            <?php if ($selectedBatch !== ''): ?>
            <div id="selected-file-records" class="border-t border-slate-200 scroll-mt-4">
                <?php $viewStats = buildStats($records); ?>
                <div class="bg-slate-950 text-white p-4 flex items-center justify-between gap-3">
                    <div>
                        <div class="text-sm font-bold">Selected File Details</div>
                        <div class="text-xs text-slate-400 mt-1"><?php echo count($records); ?> student records</div>
                    </div>
                    <a href="?saved=1" class="text-xs font-bold bg-slate-800 hover:bg-slate-700 px-3 py-2 rounded">Close Details</a>
                </div>
                <div class="grid grid-cols-1 lg:grid-cols-2 gap-4 p-4 bg-slate-50 border-b border-slate-200">
                    <div class="bg-white border border-slate-200 rounded-lg overflow-hidden">
                        <div class="px-3 py-2 bg-slate-900 text-white text-xs font-bold">Division Performance</div>
                        <table class="w-full text-xs">
                            <thead class="bg-slate-50 text-slate-500 uppercase">
                                <tr><th class="p-2 text-left">Division</th><th class="p-2 text-center">M</th><th class="p-2 text-center">F</th><th class="p-2 text-right">Total</th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($viewStats['division'] as $label => $item): if ($item['total'] < 1) continue; ?>
                                    <tr class="border-t border-slate-100"><td class="p-2 font-bold"><?php echo htmlspecialchars($label); ?></td><td class="p-2 text-center"><?php echo (int)$item['M']; ?></td><td class="p-2 text-center"><?php echo (int)$item['F']; ?></td><td class="p-2 text-right font-bold"><?php echo (int)$item['total']; ?></td></tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="bg-white border border-slate-200 rounded-lg overflow-hidden">
                        <div class="px-3 py-2 bg-slate-900 text-white text-xs font-bold">Allocation Summary</div>
                        <table class="w-full text-xs">
                            <thead class="bg-slate-50 text-slate-500 uppercase">
                                <tr><th class="p-2 text-left">Stream</th><th class="p-2 text-center">M</th><th class="p-2 text-center">F</th><th class="p-2 text-right">Total</th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($viewStats['stream'] as $label => $item): if ($item['total'] < 1) continue; ?>
                                    <tr class="border-t border-slate-100"><td class="p-2 font-bold"><?php echo htmlspecialchars($label); ?></td><td class="p-2 text-center"><?php echo (int)$item['M']; ?></td><td class="p-2 text-center"><?php echo (int)$item['F']; ?></td><td class="p-2 text-right font-bold"><?php echo (int)$item['total']; ?></td></tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
                <div class="bg-slate-950 text-white p-4 text-sm font-bold">File Records</div>
                <div class="overflow-x-auto max-h-[520px]">
                    <table class="w-full text-left text-xs">
                        <thead class="bg-slate-50 text-slate-500 uppercase">
                            <tr>
                                <th class="p-3">Exam No.</th>
                                <th class="p-3">Sex</th>
                                <th class="p-3">School</th>
                                <th class="p-3">History</th>
                                <th class="p-3">Geography</th>
                                <th class="p-3">Kiswahili</th>
                                <th class="p-3">English</th>
                                <th class="p-3">Physics</th>
                                <th class="p-3">Chemistry</th>
                                <th class="p-3">Biology</th>
                                <th class="p-3">Math</th>
                                <th class="p-3">Commerce</th>
                                <th class="p-3">Bookkeeping</th>
                                <th class="p-3">Stream</th>
                                <th class="p-3">Combination</th>
                                <th class="p-3">Created</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($records as $row): ?>
                                <tr class="border-t border-slate-100">
                                    <td class="p-3 font-mono font-bold"><?php echo htmlspecialchars($row['student_name']); ?></td>
                                    <td class="p-3 font-mono"><?php echo htmlspecialchars($row['sex'] ?? ''); ?></td>
                                    <td class="p-3"><?php echo htmlspecialchars($row['school_name']); ?></td>
                                    <td class="p-3 font-mono"><?php echo displayGrade($row['history_grade'], $row['division']); ?></td>
                                    <td class="p-3 font-mono"><?php echo displayGrade($row['geography_grade'], $row['division']); ?></td>
                                    <td class="p-3 font-mono"><?php echo displayGrade($row['kiswahili_grade'], $row['division']); ?></td>
                                    <td class="p-3 font-mono"><?php echo displayGrade($row['english_grade'], $row['division']); ?></td>
                                    <td class="p-3 font-mono"><?php echo displayGrade($row['physics_grade'], $row['division']); ?></td>
                                    <td class="p-3 font-mono"><?php echo displayGrade($row['chemistry_grade'], $row['division']); ?></td>
                                    <td class="p-3 font-mono"><?php echo displayGrade($row['biology_grade'], $row['division']); ?></td>
                                    <td class="p-3 font-mono"><?php echo displayGrade($row['math_grade'], $row['division']); ?></td>
                                    <td class="p-3 font-mono"><?php echo displayGrade($row['commerce_grade'], $row['division']); ?></td>
                                    <td class="p-3 font-mono"><?php echo displayGrade($row['bookkeeping_grade'], $row['division']); ?></td>
                                    <td class="p-3 font-bold"><?php echo htmlspecialchars($row['allocated_stream']); ?></td>
                                    <td class="p-3"><?php echo htmlspecialchars($row['recommended_combination']); ?></td>
                                    <td class="p-3 font-mono text-slate-500"><?php echo htmlspecialchars($row['created_at']); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <?php endif; ?>
        </section>
        <?php endif; ?>    </main>

    <script src="script.js?v=20260810-3"></script>
</body>
</html>
