<?php
/* עותק לעיון ולהעברה (18.11.2026). הגרסה שרצה היום: https://app.techniqa.co.il/sites/teamhazan/free/lead.php */
/**
 * המסלול החינמי של נועם חזן (3.11.2026): ליד משאיר פרטים ונפתח לו הכל בפרפורם, בלי יד אדם.
 *
 * הסדר: קודם כתיבה לקובץ ותשובה לגולש, ורק אז פרפורם. כשלון בפרפורם לא מאבד את הליד:
 * הוא שמור ב-leads.jsonl, נרשם ב-flow.log, וגיא מקבל התראה עם מה שנכשל.
 *
 * ליד חדש (טלפון לא קיים בסטודיו), קריאה אחת ל-POST /trainees:
 *   השאלון ההתחלתי (onboardingFormId) + המסלול החינמי (productId) + נועם כמאמן
 *   + הזמנה לאפליקציה בוואטסאפ של פרפורם (sendWhatsappInvite). אחריה תוכנית FBW.
 *   ההזמנה בוואטסאפ קיימת רק ביצירה: ה-API לא שולח וואטסאפ למתאמן קיים.
 * מתאמן קיים בלי מנוי פעיל (למשל מתאמן עבר שחוזר): שאלון, מסלול, תוכנית, והתראה באפליקציה.
 * מתאמן קיים עם מנוי פעיל: לא נוגעים בו (לקוח משלם לא מקבל מסלול חינמי בטעות), רק התראה לגיא.
 * TEST_PHONES עוקפים את הכלל האחרון כדי שגיא יוכל לבדוק על עצמו.
 *
 * כיבוי: NOAM_FREE_ON=false. הליד ממשיך להישמר בקובץ.
 */
const NOAM_FREE_ON = true;

const PF_API      = 'https://perform-api.otherwise.co.il/v1/automation';
const PF_KEY_FILE = __DIR__ . '/../.pf_key';   // קובץ עם מפתח הסטודיו של פרפורם, מחוץ לתיקייה הציבורית
const PF_PRODUCT  = 'cmvgsku945zd401mvhh6qewz6';   // מסלול חינמי מתחילים 4 שבועות (35 יום, ₪0)
const PF_FORM     = 'cmvmsw7jf6ibl01qsv17z9fci';   // שאלון התחלתי למתאמן/ת (INTAKE)
const PF_PROGRAM  = 'cmvr5zspu6yhu01miqw7k1u0i';   // FBW - מתחילים (TRAINING)
const PF_COACH    = 'cmvgp1a6x324601mvr9vqkbh4';   // נועם חזן
const PF_TAG      = 'מסלול חינמי';
const TEST_PHONES = [];   // טלפונים לבדיקה שעוקפים את כלל 'מנוי פעיל'
const APP_MSG     = 'היי [שם], ברוך הבא ל-Team Hazan 💪 פתחתי לך את המסלול החינמי ואת תוכנית האימונים. תתחיל מהשאלון ההתחלתי באפליקציה, ונתחיל לעבוד.';

header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex');
// teamhazan.com מוגש מ-GitHub Pages (9.11.2026, task_10ff41b937ab): מאשרים לדף שם לקרוא את התשובה.
$tqOrigin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
if (in_array($tqOrigin, ['https://teamhazan.com', 'https://www.teamhazan.com', 'https://gv2guy1.github.io'], true)) {
    header('Access-Control-Allow-Origin: ' . $tqOrigin);
    header('Vary: Origin');
}

$DIR  = __DIR__ . '/../free_leads';   // תיקייה מחוץ לתיקייה הציבורית
$FILE = $DIR . '/leads.jsonl';
$LOG  = $DIR . '/flow.log';

function reply(int $code, array $body): void
{
    http_response_code($code);
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { reply(405, ['ok' => false, 'error' => 'method']); exit; }
if (trim((string)($_POST['website'] ?? '')) !== '') { reply(200, ['ok' => true]); exit; }   // מלכודת בוטים

$clean  = fn($v) => trim(preg_replace('/[\x00-\x1F\x7F<>]+/u', ' ', (string)$v) ?? '');
$first  = mb_substr($clean($_POST['first'] ?? ''), 0, 40);
$last   = mb_substr($clean($_POST['last'] ?? ''), 0, 40);
$gender = in_array($_POST['gender'] ?? '', ['MALE', 'FEMALE'], true) ? $_POST['gender'] : '';
$digits = preg_replace('/\D/', '', (string)($_POST['phone'] ?? '')) ?? '';
if (strpos($digits, '972') === 0) $digits = '0' . substr($digits, 3);
$test   = ($_POST['test'] ?? '') === '1';

if (mb_strlen($first) < 2 || mb_strlen($last) < 1 || !preg_match('/^05\d{8}$/', $digits)) {
    reply(422, ['ok' => false, 'error' => 'invalid']);
    exit;
}

$ip  = (string)($_SERVER['REMOTE_ADDR'] ?? '');
$now = time();

// לחיצה כפולה והצפה: ההחלטה לפני הכתיבה, לפי הקובץ.
$skip = '';
if (is_file($FILE)) {
    $fromIp = 0;
    foreach (array_slice((array)@file($FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES), -300) as $l) {
        $d = json_decode((string)$l, true);
        if (!is_array($d)) continue;
        $age = $now - (int)strtotime((string)($d['ts'] ?? ''));
        if (($d['phone'] ?? '') === $digits && $age < 600) $skip = 'dup_10min';
        if (($d['ip'] ?? '') === $ip && $age < 3600) $fromIp++;
    }
    if ($fromIp >= 20) $skip = 'ip_flood';
}

$row = [
    'ts'     => date('c'),
    'first'  => $first,
    'last'   => $last,
    'phone'  => $digits,
    'gender' => $gender,
    'test'   => $test,
    'utm'    => mb_substr($clean($_POST['utm'] ?? ''), 0, 120),
    'ip'     => $ip,
    'ua'     => mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200),
];
if (!is_dir($DIR)) @mkdir($DIR, 0750, true);
if (@file_put_contents($FILE, json_encode($row, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX) === false) {
    reply(500, ['ok' => false, 'error' => 'store']);
    exit;
}

// הגולש לא מחכה לפרפורם.
ignore_user_abort(true);
reply(200, ['ok' => true]);
if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();

function flog(string $file, string $line): void
{
    @file_put_contents($file, date('c') . ' ' . $line . "\n", FILE_APPEND | LOCK_EX);
}

function pf(string $method, string $path, ?array $body = null): array
{
    $key = trim((string)@file_get_contents(PF_KEY_FILE));
    if ($key === '') return ['ok' => false, 'http' => 0, 'msg' => 'no_key', 'data' => null];
    $ch = curl_init(PF_API . $path);
    $opt = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $key,
            'x-nonce: ' . bin2hex(random_bytes(16)),
            'x-timestamp: ' . (string)round(microtime(true) * 1000),
        ],
    ];
    if ($body !== null) $opt[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE);
    curl_setopt_array($ch, $opt);
    $res  = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    $json = is_string($res) ? json_decode($res, true) : null;
    $ok   = $code >= 200 && $code < 300 && is_array($json) && ($json['success'] ?? false) === true;
    return ['ok' => $ok, 'http' => $code, 'msg' => (string)($json['message'] ?? $err), 'data' => $json['data'] ?? null];
}

/** התראה לבעל העסק על כל ליד. להחליף בשליחה שלך (מייל, וואטסאפ דרך Green API וכו'). */
function tell_guy(string $text): void
{
    // דוגמה עם מייל: @mail('teamhazann@gmail.com', 'מסלול חינמי: ליד', $text, 'Content-Type: text/plain; charset=utf-8');
}

$tag  = 'phone=..' . substr($digits, -4);
$who  = "$first $last · $digits" . ($test ? ' · טסט' : '');
if (!NOAM_FREE_ON) { flog($LOG, "off $tag"); exit; }
if ($skip !== '')  { flog($LOG, "skip $skip $tag"); exit; }

try {

    $steps = [];
    $mark  = function (string $name, array $r) use (&$steps, $LOG, $tag) {
        $steps[] = ($r['ok'] ? '✅ ' : '❌ ') . $name . ($r['ok'] ? '' : ' (' . $r['http'] . ' ' . mb_substr($r['msg'], 0, 120) . ')');
        flog($LOG, ($r['ok'] ? 'ok ' : 'FAIL ') . "$name http={$r['http']} $tag" . ($r['ok'] ? '' : ' msg=' . mb_substr($r['msg'], 0, 200)));
        return $r['ok'];
    };

    $found = pf('GET', '/trainees/by-phone/' . $digits);
    if (!$found['ok']) {
        $mark('חיפוש לפי טלפון', $found);
        tell_guy("⚠️ מסלול חינמי נועם: ליד נשמר אבל פרפורם לא ענה\n$who\n" . implode("\n", $steps));
        exit;
    }
    $trainee = $found['data']['trainee'] ?? null;
    $today   = date('Y-m-d');

    if (!$trainee) {
        // ליד חדש: מתאמן + שאלון + מסלול + מאמן + הזמנה בוואטסאפ, בקריאה אחת.
        $body = [
            'firstName'          => $first,
            'lastName'           => $last,
            'phone'              => $digits,
            'externalId'         => 'thfree-' . $digits,
            'coachIds'           => [PF_COACH],
            'tags'               => [PF_TAG],
            'onboardingFormId'   => PF_FORM,
            'productId'          => PF_PRODUCT,
            'startedOn'          => $today,
            'sendWhatsappInvite' => true,
            'onDuplicatePhone'   => 'return_existing',
        ];
        if ($gender !== '') $body['gender'] = $gender;
        $c = pf('POST', '/trainees', $body);
        $mark('פתיחת מתאמן + שאלון + מסלול חינמי + הזמנה בוואטסאפ', $c);
        $id = (string)($c['data']['trainee']['id'] ?? $c['data']['id'] ?? '');
        if ($id === '') {
            tell_guy("❌ מסלול חינמי נועם: לא נפתח מתאמן\n$who\n" . implode("\n", $steps));
            exit;
        }
        $mode = 'new';
    } else {
        $id   = (string)$trainee['id'];
        $subs = pf('GET', "/trainees/$id/subscriptions");
        $active = false;
        foreach ((array)($subs['data']['items'] ?? []) as $s) {
            if (($s['status'] ?? '') === 'ACTIVE' && ($s['productId'] ?? '') !== PF_PRODUCT
                && (empty($s['endsOn']) || strtotime($s['endsOn']) > $now)) $active = true;
        }
        if ($active && !in_array($digits, TEST_PHONES, true)) {
            flog($LOG, "skip existing_active $tag");
            tell_guy("ℹ️ מסלול חינמי נועם: השאיר פרטים מתאמן שכבר במנוי פעיל, לא שיניתי לו כלום\n$who");
            exit;
        }
        $mode = 'existing';
        $mark('שאלון התחלתי', pf('POST', "/trainees/$id/forms/assign", ['formTemplateId' => PF_FORM, 'notify' => true]));
        $mark('מסלול חינמי', pf('POST', "/trainees/$id/subscription", ['productId' => PF_PRODUCT, 'startedOn' => $today, 'notify' => true]));
    }

    $p = pf('POST', "/trainees/$id/programs/assign", ['templateId' => PF_PROGRAM, 'startsOn' => $today, 'notify' => true]);
    if (!$p['ok'] && $p['http'] === 409) $p['ok'] = true;   // כבר מחוברת אליו: זה המצב הרצוי
    $mark('תוכנית אימונים FBW - מתחילים', $p);

    if ($mode === 'existing') {
        $mark('התראה באפליקציה (מתאמן קיים, אין וואטסאפ דרך ה-API)', pf('POST', "/trainees/$id/message", ['message' => APP_MSG]));
    }

    $bad = count(array_filter($steps, fn($s) => strpos($s, '❌') === 0));
    tell_guy(($bad ? '⚠️' : '🟢') . ' מסלול חינמי נועם: ' . ($mode === 'new' ? 'ליד חדש' : 'מתאמן קיים') . "\n$who\n" . implode("\n", $steps));
} catch (\Throwable $e) {
    flog($LOG, 'EXCEPTION ' . $tag . ' ' . mb_substr($e->getMessage(), 0, 200));
    tell_guy("❌ מסלול חינמי נועם: תקלה בקוד\n$who\n" . mb_substr($e->getMessage(), 0, 200));
}
