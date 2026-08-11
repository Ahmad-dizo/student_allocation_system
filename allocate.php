<?php
require_once 'db.php';

// index.php hui-include faili hii ili kutumia functions za allocation. JSON headers na
// error handler huwashwa tu allocate.php inapoitwa moja kwa moja na JavaScript.
$isAllocationEndpoint = realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__);
if ($isAllocationEndpoint) {
    header('Content-Type: application/json; charset=utf-8');
    set_error_handler(function($errno, $errstr, $errfile, $errline) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Server error: ' . $errstr]);
        exit;
    });
}

// Soma API key na mipangilio mingine kutoka .env bila kuiandika ndani ya code.
function loadEnv($filePath = __DIR__ . '/.env') {
    if (!file_exists($filePath)) return [];
    $env = [];
    $lines = file($filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        if (strpos($line, '=') === false || strpos($line, '#') === 0) continue;
        list($key, $value) = explode('=', $line, 2);
        $env[trim($key)] = trim(trim($value), "\"'");
    }
    return $env;
}

$ENV_CONFIG = loadEnv();
$GEMINI_API_KEY = $ENV_CONFIG['GEMINI_API_KEY'] ?? null;
$GEMINI_MODEL = $ENV_CONFIG['GEMINI_MODEL'] ?? 'gemini-3.6-flash';
$USE_API = isset($ENV_CONFIG['USE_API']) && strtolower($ENV_CONFIG['USE_API']) === 'true';

function ensureTables() {
    // Hakikisha tables na columns muhimu za mfumo zipo kwenye database.
    global $pdo;

    $pdo->exec("CREATE TABLE IF NOT EXISTS users (
        id INT AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(50) NOT NULL UNIQUE,
        email VARCHAR(190) DEFAULT NULL UNIQUE,
        password VARCHAR(255) NOT NULL,
        full_name VARCHAR(100) NOT NULL,
        role VARCHAR(50) NOT NULL DEFAULT 'academic',
        status VARCHAR(20) NOT NULL DEFAULT 'active',
        created_by INT DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $userColumns = [
        'email' => "ALTER TABLE users ADD COLUMN email VARCHAR(190) DEFAULT NULL UNIQUE AFTER username",
        'status' => "ALTER TABLE users ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT 'active' AFTER role",
        'created_by' => "ALTER TABLE users ADD COLUMN created_by INT DEFAULT NULL AFTER status"
    ];
    foreach ($userColumns as $column => $sql) {
        $check = $pdo->query("SHOW COLUMNS FROM users LIKE " . $pdo->quote($column));
        if ($check->rowCount() === 0) $pdo->exec($sql);
    }
    $pdo->exec("UPDATE users SET role = 'academic' WHERE role NOT IN ('super_admin', 'admin', 'academic')");

    $pdo->exec("CREATE TABLE IF NOT EXISTS password_otps (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        purpose VARCHAR(30) NOT NULL,
        otp_hash VARCHAR(255) NOT NULL,
        expires_at DATETIME NOT NULL,
        attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
        used_at DATETIME DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_otp_user_purpose (user_id, purpose, created_at),
        CONSTRAINT fk_password_otp_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS allocation_files (
        id INT AUTO_INCREMENT PRIMARY KEY,
        batch_id VARCHAR(40) NOT NULL UNIQUE,
        file_name VARCHAR(255) NOT NULL,
        student_count INT NOT NULL DEFAULT 0,
        science_count INT NOT NULL DEFAULT 0,
        arts_count INT NOT NULL DEFAULT 0,
        business_count INT NOT NULL DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS allocations (
        id INT AUTO_INCREMENT PRIMARY KEY,
        batch_id VARCHAR(40) DEFAULT NULL,
        student_name VARCHAR(150) NOT NULL,
        sex CHAR(1) DEFAULT NULL,
        school_name VARCHAR(150) NOT NULL DEFAULT 'Unknown School',
        math_grade CHAR(1) DEFAULT 'F',
        physics_grade CHAR(1) DEFAULT 'F',
        chemistry_grade CHAR(1) DEFAULT 'F',
        biology_grade CHAR(1) DEFAULT 'F',
        english_grade CHAR(1) DEFAULT 'F',
        kiswahili_grade CHAR(1) DEFAULT 'F',
        history_grade CHAR(1) DEFAULT 'F',
        geography_grade CHAR(1) DEFAULT 'F',
        bookkeeping_grade CHAR(1) DEFAULT 'F',
        commerce_grade CHAR(1) DEFAULT 'F',
        allocated_stream VARCHAR(50) NOT NULL,
        division VARCHAR(10) DEFAULT NULL,
        points INT DEFAULT NULL,
        recommended_combination VARCHAR(100) DEFAULT NULL,
        decision_reason TEXT DEFAULT NULL,
        reference_code VARCHAR(30) NOT NULL UNIQUE,
        academic_counsel TEXT NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_batch_id (batch_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $check = $pdo->query("SHOW COLUMNS FROM allocations LIKE 'sex'");
    if ($check->rowCount() === 0) {
        $pdo->exec("ALTER TABLE allocations ADD COLUMN sex CHAR(1) DEFAULT NULL AFTER student_name");
    }
}

function points($grade) {
    // Badilisha grade kuwa pointi zinazotumika kulinganisha combinations.
    switch (strtoupper(trim($grade))) {
        case 'A': return 5;
        case 'B': return 4;
        case 'C': return 3;
        case 'D': return 2;
        default: return 0;
    }
}

function qualifiesC2D1($items) {
    // Thibitisha sharti la masomo matatu: angalau C mbili na D moja.
    $c = 0;
    foreach ($items as $p) {
        if ($p < 2) return false;
        if ($p >= 3) $c++;
    }
    return count($items) === 3 && $c >= 2;
}

function divisionFromGrades($grades, $parsedDivision = null) {
    // Tumia Division ya faili ikiwa ni halali; vinginevyo ikokotoe kutoka grades.
    if ($parsedDivision !== null && trim($parsedDivision) !== '') {
        $d = strtoupper(trim($parsedDivision));
        if (in_array($d, ['I', 'II', 'III', 'IV', '0', 'ABS'])) return $d;
    }

    $map = ['A' => 1, 'B' => 2, 'C' => 3, 'D' => 4, 'F' => 5];
    $vals = [];
    foreach ($grades as $g) $vals[] = $map[strtoupper(trim($g))] ?? 5;
    sort($vals);
    $sum = array_sum(array_slice($vals, 0, 7));

    if ($sum > 33) return ['division' => '0', 'points' => $sum];
    if ($sum <= 17) return ['division' => 'I', 'points' => $sum];
    if ($sum <= 21) return ['division' => 'II', 'points' => $sum];
    if ($sum <= 25) return ['division' => 'III', 'points' => $sum];
    return ['division' => 'IV', 'points' => $sum];
}

function calculateAllocation($studentName, $schoolName, $grades, $parsedDivision = null) {
    // Panga mwanafunzi kwenye Science, Arts, Business au Failed kwa sheria za mfumo.
    $div = divisionFromGrades($grades, $parsedDivision);
    $division = is_array($div) ? $div['division'] : $div;
    $totalPoints = is_array($div) ? $div['points'] : null;

    $m = points($grades['math'] ?? '');
    $p = points($grades['physics'] ?? '');
    $c = points($grades['chemistry'] ?? '');
    $b = points($grades['biology'] ?? '');
    $g = points($grades['geography'] ?? '');
    $bk = points($grades['bookkeeping'] ?? '');
    $cm = points($grades['commerce'] ?? '');
    $h = points($grades['history'] ?? '');
    $e = points($grades['english'] ?? '');
    $k = points($grades['kiswahili'] ?? '');

    $pcm = qualifiesC2D1([$m, $p, $c]);
    $pcb = qualifiesC2D1([$p, $c, $b]);
    $cbg = qualifiesC2D1([$c, $b, $g]);
    $pgm = qualifiesC2D1([$p, $g, $m]);
    $cbm = qualifiesC2D1([$c, $b, $m]);
    $science = $pcm || $pcb || $cbg || $pgm || $cbm;
    $business = qualifiesC2D1([$m, $bk, $cm]);
    $arts = ($h >= 3 && $g >= 3 && ($e >= 3 || $k >= 3));

    $scienceCombinations = [];
    if ($pcm) $scienceCombinations['PCM'] = $m + $p + $c;
    if ($pcb) $scienceCombinations['PCB'] = $p + $c + $b;
    if ($cbg) $scienceCombinations['CBG'] = $c + $b + $g;
    if ($pgm) $scienceCombinations['PGM'] = $p + $g + $m;
    if ($cbm) $scienceCombinations['CBM'] = $c + $b + $m;

    $bestScienceCombination = null;
    $bestScienceScore = -1;
    foreach ($scienceCombinations as $combination => $score) {
        if ($score > $bestScienceScore) {
            $bestScienceCombination = $combination;
            $bestScienceScore = $score;
        }
    }
    $businessScore = $m + $bk + $cm;

    if ($division === 'ABS') {
        $stream = 'FAILED';
        $combo = 'Absent';
        $reason = 'Student was absent during the examination.';
    } elseif ($division === '0') {
        $stream = 'FAILED';
        $combo = 'Not Qualified';
        $reason = 'The result does not meet the minimum allocation threshold.';
    } elseif ($business && (!$science || $businessScore > $bestScienceScore)) {
        $stream = 'BUSINESS';
        $combo = 'Business';
        $reason = $science
            ? 'Business performance is stronger than the best qualifying Science combination.'
            : 'The student meets the C2D1 rule in Mathematics, Bookkeeping and Commerce.';
    } elseif ($science) {
        $stream = 'SCIENCE';
        $combo = $bestScienceCombination;
        $reason = $business
            ? 'Science remains the priority because its best combination score is equal to or higher than Business.'
            : 'The student meets the C2D1 science-combination rule.';
    } elseif ($arts) {
        $stream = 'ARTS';
        $combo = 'Arts';
        $reason = 'The student meets the Arts language and social-science criteria.';
    } else {
        $scienceScore = ($m * 1.5) + $p + $c + $b;
        $artsScore = ($h * 1.2) + ($g * 1.2) + $e + $k;
        if ($scienceScore >= $artsScore && ($m >= 2 || $p >= 2 || $c >= 2 || $b >= 2)) {
            $stream = 'SCIENCE';
            $combo = 'General Science';
        } else {
            $stream = 'ARTS';
            $combo = 'General Arts';
        }
        $reason = 'The student was allocated by weighted fallback while still enforcing strict Business rules.';
    }

    return [
        'stream' => $stream,
        'division' => $division,
        'points' => $totalPoints,
        'recommended_combination' => $combo,
        'reason' => $reason,
        'reference_code' => 'REF-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8)),
        'counsel' => $reason
    ];
}

function allocateStudent($studentName, $schoolName, $grades, $parsedDivision = null) {
    global $USE_API, $GEMINI_API_KEY;

    // Sheria za ndani ndizo chanzo kikuu; jibu la API linakubaliwa tu likilingana nazo.
    $local = calculateAllocation($studentName, $schoolName, $grades, $parsedDivision);
    $local['api_used'] = false;

    if (!$USE_API || !$GEMINI_API_KEY) {
        $local['allocation_source'] = 'LOCAL';
        $local['fallback_reason'] = !$USE_API ? 'API is disabled.' : 'API key is missing.';
        return $local;
    }

    $api = allocateWithGemini(
        $studentName,
        $schoolName,
        $grades,
        $local['division'],
        $GEMINI_API_KEY
    );

    if ($api === null) {
        $local['allocation_source'] = 'LOCAL';
        $local['fallback_reason'] = 'API failed or exceeded the 15-second timeout.';
        return $local;
    }

    $validStream = strtoupper(trim($api['stream'] ?? '')) === $local['stream'];
    $validCombination = strcasecmp(
        trim($api['recommended_combination'] ?? ''),
        $local['recommended_combination']
    ) === 0;

    if (!$validStream || !$validCombination) {
        $local['allocation_source'] = 'LOCAL';
        $local['fallback_reason'] = 'API result did not comply with the local allocation rules.';
        return $local;
    }

    // Hifadhi Division/points za ndani na tumia maelezo ya API baada ya kuthibitishwa.
    $api['division'] = $local['division'];
    $api['points'] = $local['points'];
    $api['stream'] = $local['stream'];
    $api['recommended_combination'] = $local['recommended_combination'];
    $api['allocation_source'] = 'API';
    $api['fallback_reason'] = null;
    return $api;
}

// Tuma mwanafunzi mmoja Gemini API ili kupata maelezo ya ushauri wa allocation.
function allocateWithGemini($studentName, $schoolName, $grades, $parsedDivision, $apiKey) {
    global $GEMINI_MODEL;
    if (!$apiKey) return null;

    $systemPrompt = "You are an education allocation expert for Tanzania NECTA results. Allocate students to streams based on these EXACT rules:

RULES:
1. If Division = 'ABS' → Stream: FAILED, Combination: Absent, Reason: Student was absent during the examination.
2. If Division = '0' → Stream: FAILED, Combination: Not Qualified, Reason: The result does not meet the minimum allocation threshold.
3. SCIENCE = Any of: (Math≥C, Physics≥D, Chemistry≥D), (Physics≥C, Chemistry≥D, Biology≥D), (Chemistry≥C, Biology≥D, Geography≥D), (Physics≥C, Geography≥D, Math≥D), (Chemistry≥C, Biology≥D, Math≥D)
   - If Math≥C, Physics≥D, Chemistry≥D → PCM
   - If Physics≥C, Chemistry≥D, Biology≥D → PCB
   - If Chemistry≥C, Biology≥D, Geography≥D → CBG
   - If Physics≥C, Geography≥D, Math≥D → PGM
   - Else CBM
   Reason: Science has priority because the student meets the C2D1 science-combination rule.
4. BUSINESS = Mathematics, Bookkeeping and Commerce satisfy C2D1. If both Business and Science qualify, compare Business grade points with the best qualifying Science combination. Choose Business only when its score is higher; on an equal score choose Science.
   Reason: The student meets the C2D1 rule in Mathematics, Bookkeeping and Commerce.
5. ARTS = History≥C, Geography≥C, (English≥C OR Kiswahili≥C)
   Reason: The student meets the Arts language and social-science criteria.
6. ELSE = Weighted score:
   - ScienceScore = (Math×1.5) + Physics + Chemistry + Biology
   - ArtsScore = (History×1.2) + (Geography×1.2) + English + Kiswahili
   If ScienceScore ≥ ArtsScore and any MPCH ≥ D → General Science
   Else → General Arts
   Reason: The student was allocated by weighted fallback while still enforcing strict Business rules.

GRADE POINTS: A=5, B=4, C=3, D=2, F=0

Return ONLY valid JSON: {\"stream\": \"SCIENCE|ARTS|BUSINESS|FAILED\", \"combination\": \"PCM|PCB|CBG|PGM|CBM|Business|Arts|General Science|General Arts|Absent|Not Qualified\", \"reason\": \"explanation\"}";

    $grades_text = "Division: {$parsedDivision}, Math: {$grades['math']}, Physics: {$grades['physics']}, Chemistry: {$grades['chemistry']}, Biology: {$grades['biology']}, English: {$grades['english']}, Kiswahili: {$grades['kiswahili']}, History: {$grades['history']}, Geography: {$grades['geography']}, Bookkeeping: {$grades['bookkeeping']}, Commerce: {$grades['commerce']}";

    $payload = [
        'contents' => [
            [
                'parts' => [
                    ['text' => $systemPrompt . "\n\nAllocate this student:\n" . $grades_text]
                ]
            ]
        ]
    ];

    $ch = curl_init(
        'https://generativelanguage.googleapis.com/v1beta/models/' .
        rawurlencode($GEMINI_MODEL) .
        ':generateContent'
    );
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'x-goog-api-key: ' . $apiKey
        ],
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode !== 200 || !$response) return null;

    $decoded = json_decode($response, true);
    if (!isset($decoded['candidates'][0]['content']['parts'][0]['text'])) return null;

    $text = $decoded['candidates'][0]['content']['parts'][0]['text'];
    
    // Ondoa alama za code fence na utoe JSON safi kutoka kwenye jibu la API.
    if (preg_match('/\{.*?\}/s', $text, $matches)) {
        $result = json_decode($matches[0], true);
        if (isset($result['stream']) && isset($result['combination'])) {
            return [
                'stream' => $result['stream'],
                'division' => $parsedDivision,
                'points' => null,
                'recommended_combination' => $result['combination'],
                'reason' => $result['reason'] ?? 'AI-based allocation',
                'reference_code' => 'REF-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8)),
                'counsel' => $result['reason'] ?? 'AI-based allocation',
                'api_used' => true
            ];
        }
    }

    return null;
}

function allocateBatchWithGemini($preparedStudents, $apiKey) {
    // Tuma kundi lote kwa request moja ili kupunguza muda wa kusubiri API.
    global $GEMINI_MODEL;
    if (!$apiKey || count($preparedStudents) === 0) return null;

    $items = [];
    foreach ($preparedStudents as $item) {
        $items[] = [
            'name' => $item['student']['name'],
            'division' => $item['local']['division'],
            'grades' => $item['grades']
        ];
    }

    $prompt = "Allocate every student using these exact rules. Grade points: A=5, B=4, C=3, D=2, F=0.
Priority: ABS=>FAILED/Absent; Division 0=>FAILED/Not Qualified.
SCIENCE qualifies when any C2D1 combination qualifies: PCM(Math,Physics,Chemistry), PCB(Physics,Chemistry,Biology), CBG(Chemistry,Biology,Geography), PGM(Physics,Geography,Math), CBM(Chemistry,Biology,Math). C2D1 means all three are at least D and at least two are C or above.
BUSINESS qualifies when Math, Bookkeeping, Commerce satisfy C2D1. When both Science and Business qualify, compare the Business point total with the highest qualifying Science-combination point total. Choose Business only if its score is higher; choose Science when tied.
Then ARTS when History>=C, Geography>=C, and English>=C or Kiswahili>=C.
Otherwise compare ScienceScore=(Math*1.5)+Physics+Chemistry+Biology with ArtsScore=(History*1.2)+(Geography*1.2)+English+Kiswahili. Choose General Science only when ScienceScore>=ArtsScore and any of Math/Physics/Chemistry/Biology>=D; otherwise General Arts.
Return only JSON with this shape: {\"results\":[{\"name\":\"exam number\",\"stream\":\"SCIENCE|ARTS|BUSINESS|FAILED\",\"combination\":\"PCM|PCB|CBG|PGM|CBM|Business|Arts|General Science|General Arts|Absent|Not Qualified\",\"reason\":\"short explanation\"}]}.
Students:\n" . json_encode($items, JSON_UNESCAPED_SLASHES);

    $payload = [
        'contents' => [[
            'parts' => [['text' => $prompt]]
        ]],
        'generationConfig' => [
            'responseMimeType' => 'application/json',
            'temperature' => 0
        ]
    ];

    $ch = curl_init(
        'https://generativelanguage.googleapis.com/v1beta/models/' .
        rawurlencode($GEMINI_MODEL) .
        ':generateContent'
    );
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'x-goog-api-key: ' . $apiKey
        ],
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($httpCode !== 200 || !$response) return null;

    $decoded = json_decode($response, true);
    $text = $decoded['candidates'][0]['content']['parts'][0]['text'] ?? '';
    $result = json_decode($text, true);
    if (!is_array($result['results'] ?? null)) return null;

    $byName = [];
    foreach ($result['results'] as $row) {
        $name = strtoupper(trim($row['name'] ?? ''));
        if ($name !== '') $byName[$name] = $row;
    }
    return $byName;
}

ensureTables();

// index.php ikii-include faili hii, rudisha functions bila kuendesha endpoint.
if (!$isAllocationEndpoint) {
    return;
}

session_start();
// Ruhusu allocation kwa mtumiaji aliyeingia na mwenye akaunti active pekee.
if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'message' => 'Your session has expired. Please log in again.']);
    exit;
}
$authStmt = $pdo->prepare("SELECT status FROM users WHERE id = ? LIMIT 1");
$authStmt->execute([$_SESSION['user_id']]);
if ($authStmt->fetchColumn() !== 'active') {
    session_destroy();
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'This account is blocked or no longer exists.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Invalid request.']);
    exit;
}

$action = $_POST['action'] ?? '';
if ($action !== 'bulk') {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Only bulk allocation is enabled.']);
    exit;
}

$students = json_decode($_POST['students_json'] ?? '', true);
if (!is_array($students) || count($students) === 0) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'No students were uploaded.']);
    exit;
}

$unique = [];
// Ondoa exam numbers zisizo sahihi na duplicates kabla ya allocation.
foreach ($students as $student) {
    $name = strtoupper(trim($student['name'] ?? ''));
    if (!preg_match('/^[SP][0-9]{4}\\/[0-9]{4}$/', $name)) continue;
    $unique[$name] = $student;
}

$students = array_values($unique);
$rawFileName = trim($_POST['file_name'] ?? 'Uploaded File');
$fileName = preg_replace('/[^A-Za-z0-9 _.-]/', '', $rawFileName);
$fileName = $fileName !== '' ? $fileName : 'Uploaded File';
$batchId = 'BATCH-' . date('YmdHis') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
$counts = ['SCIENCE' => 0, 'ARTS' => 0, 'BUSINESS' => 0];
$results = [];

try {
    // Andaa grades na uamuzi wa sheria za ndani kwa kila mwanafunzi.
    $preparedStudents = [];
    foreach ($students as $student) {
        $grades = [
            'math' => $student['math'] ?? '',
            'physics' => $student['physics'] ?? '',
            'chemistry' => $student['chemistry'] ?? '',
            'biology' => $student['biology'] ?? '',
            'english' => $student['english'] ?? '',
            'kiswahili' => $student['kiswahili'] ?? '',
            'history' => $student['history'] ?? '',
            'geography' => $student['geography'] ?? '',
            'bookkeeping' => $student['bookkeeping'] ?? '',
            'commerce' => $student['commerce'] ?? ''
        ];
        $preparedStudents[] = [
            'student' => $student,
            'grades' => $grades,
            'local' => calculateAllocation(
                $student['name'],
                $student['schoolName'] ?? 'Unknown School',
                $grades,
                $student['parsedDivision'] ?? null
            )
        ];
    }

    // API ikifeli au kuzidi sekunde 15, wanafunzi wanaendelea kwa sheria za ndani.
    $apiBatch = ($USE_API && $GEMINI_API_KEY)
        ? allocateBatchWithGemini($preparedStudents, $GEMINI_API_KEY)
        : null;

    $stmt = $pdo->prepare("INSERT INTO allocations
        (batch_id, student_name, sex, school_name, math_grade, physics_grade, chemistry_grade, biology_grade, english_grade, kiswahili_grade, history_grade, geography_grade, bookkeeping_grade, commerce_grade, allocated_stream, division, points, recommended_combination, decision_reason, reference_code, academic_counsel)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

    // Hifadhi kila mwanafunzi na ukubali jibu la API likilingana na sheria za ndani.
    foreach ($preparedStudents as $i => $prepared) {
        $student = $prepared['student'];
        $grades = $prepared['grades'];
        $alloc = $prepared['local'];
        $alloc['api_used'] = false;
        $alloc['allocation_source'] = 'LOCAL';
        $alloc['fallback_reason'] = $apiBatch === null
            ? 'Batch API failed or exceeded the 15-second timeout.'
            : 'API result was missing or did not comply with local rules.';

        $api = $apiBatch[strtoupper($student['name'])] ?? null;
        if (
            is_array($api) &&
            strtoupper(trim($api['stream'] ?? '')) === $alloc['stream'] &&
            strcasecmp(trim($api['combination'] ?? ''), $alloc['recommended_combination']) === 0
        ) {
            $apiReason = trim($api['reason'] ?? '');
            if ($apiReason !== '') {
                $alloc['reason'] = $apiReason;
                $alloc['counsel'] = $apiReason;
            }
            $alloc['api_used'] = true;
            $alloc['allocation_source'] = 'API';
            $alloc['fallback_reason'] = null;
        }
        
        if (!isset($alloc['stream'])) {
            throw new Exception('Allocation failed for student ' . $i);
        }

        if (isset($counts[$alloc['stream']])) $counts[$alloc['stream']]++;

        $stmt->execute([
            $batchId,
            $student['name'],
            $student['parsedSex'] ?? null,
            $student['schoolName'] ?? 'Unknown School',
            $grades['math'],
            $grades['physics'],
            $grades['chemistry'],
            $grades['biology'],
            $grades['english'],
            $grades['kiswahili'],
            $grades['history'],
            $grades['geography'],
            $grades['bookkeeping'],
            $grades['commerce'],
            $alloc['stream'],
            $alloc['division'],
            $alloc['points'],
            $alloc['recommended_combination'],
            $alloc['reason'],
            $alloc['reference_code'],
            $alloc['counsel']
        ]);

        $results[] = array_merge([
            'name' => $student['name'],
            'school' => $student['schoolName'] ?? 'Unknown School'
        ], $alloc);
    }

    $fileStmt = $pdo->prepare("INSERT INTO allocation_files (batch_id, file_name, student_count, science_count, arts_count, business_count) VALUES (?, ?, ?, ?, ?, ?)");
    $fileStmt->execute([$batchId, $fileName, count($students), $counts['SCIENCE'], $counts['ARTS'], $counts['BUSINESS']]);

    echo json_encode([
        'status' => 'success',
        'message' => count($students) . ' unique students have been allocated and saved.',
        'batch_id' => $batchId,
        'file_name' => $fileName,
        'data' => $results
    ]);
    exit;

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Error: ' . $e->getMessage()]);
    exit;
}
