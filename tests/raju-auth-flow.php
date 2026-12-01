<?php
// 재정 × raju-auth × 교적 연결 시험. 내 컴퓨터에서만 쓴다.
//   php tests/raju-auth-flow.php
// 필요한 것: raju-auth 저장소(기본 ../raju-auth, RAJU_AUTH_DIR), 교적 저장소의 새 버전(기본 ../ch-manage, CM_DIR),
//            MariaDB, DB 접속 파일(AU_TEST_DB_CNF, 기본 ../raju-auth/tests/env/db.cnf 의 [client])
// 하는 일:
//   A. 업그레이드: 지금 버전(main) 교적·재정을 설치해 계정·승인·역할을 만들고 → raju-auth → 새 교적 → 새 재정 →
//      같은 아이디·비밀번호로 들어가고 역할·열람·결재가 그대로인지
//   B. 새로 설치: raju-auth → 교적 → 재정 → 관리자 입장 → 역할 지정 → 사용 정지 즉시 반영, 체험 계정
declare(strict_types=1);

$FM = dirname(__DIR__);
$RA = realpath(getenv('RAJU_AUTH_DIR') ?: $FM . '/../raju-auth');
$CM = realpath(getenv('CM_DIR') ?: $FM . '/../ch-manage');
$ENV = __DIR__ . '/env/ra';
$WWW = $ENV . '/www';
$PORT = 8098;
$BASE = "http://127.0.0.1:$PORT";
$DBNAME = 'fmratest';

$cnfFile = getenv('AU_TEST_DB_CNF') ?: $RA . '/tests/env/db.cnf';
if (!$RA || !$CM || !is_file($cnfFile)) exit("raju-auth·교적 저장소나 DB 접속 파일을 찾지 못했습니다. ($cnfFile)\n");
$cnf = parse_ini_file($cnfFile, true, INI_SCANNER_RAW)['client'];
$db = ['host' => $cnf['host'] ?? '127.0.0.1', 'port' => (int)($cnf['port'] ?? 3306), 'user' => $cnf['user'], 'pass' => $cnf['password'] ?? '', 'name' => $DBNAME];

function rrmdir(string $d): void
{
    if (!is_dir($d)) return;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir($d);
}
function rcopy(string $from, string $to): void
{
    @mkdir($to, 0777, true);
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $f) {
        $dest = $to . substr($f->getPathname(), strlen($from));
        $f->isDir() ? @mkdir($dest, 0777, true) : copy($f->getPathname(), $dest);
    }
}
function fresh_db(): PDO
{
    global $db, $DBNAME;
    $root = new PDO("mysql:host={$db['host']};port={$db['port']};charset=utf8mb4", $db['user'], $db['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $root->exec("DROP DATABASE IF EXISTS `$DBNAME`");
    $root->exec("CREATE DATABASE `$DBNAME` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    return pdo(true);
}
function pdo(bool $new = false): PDO
{
    global $db;
    static $p = null;
    if ($new) $p = null;
    return $p ??= new PDO("mysql:host={$db['host']};port={$db['port']};dbname={$db['name']};charset=utf8mb4", $db['user'], $db['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
}
function one(string $sql): mixed
{
    return pdo()->query($sql)->fetchColumn();
}
/** 서버 파일을 www/<folder> 에 놓는다 (data 폴더는 지키고 나머지는 바꾼다) */
function place(string $folder, string $serverDir): void
{
    global $WWW;
    foreach (['api', 'install', 'migrations'] as $d) {
        rrmdir("$WWW/$folder/$d");
        rcopy("$serverDir/$d", "$WWW/$folder/$d");
    }
    @mkdir("$WWW/$folder/data", 0777, true);
}
function old_server(string $repo, string $name): string
{
    global $ENV;
    $old = "$ENV/old-$name";
    rrmdir($old);
    @mkdir($old, 0777, true);
    exec('git -C ' . escapeshellarg($repo) . ' archive --format=zip -o ' . escapeshellarg("$old/main.zip") . ' main server', $o, $rc);
    $zip = new ZipArchive();
    if ($rc === 0 && $zip->open("$old/main.zip") === true) { $zip->extractTo($old); $zip->close(); }
    if (!is_dir("$old/server/api")) exit("지금 버전(main)의 $name 파일을 꺼내지 못했습니다.\n");
    return "$old/server";
}

// ---------- 시험 서버 ----------
rrmdir($WWW);
@mkdir($WWW, 0777, true);
file_put_contents($ENV . '/router.php', <<<'PHP'
<?php
// 시험용 라우터: /auth/* 는 raju-auth, /cm/api/* · /fm/api/* 는 각 API (운영의 .htaccess 역할)
$u = rawurldecode((string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
$root = __DIR__ . '/www';
if (str_starts_with($u, '/auth/') && !str_starts_with($u, '/auth/install') && !str_starts_with($u, '/auth/assets')) {
    $_SERVER['SCRIPT_NAME'] = '/auth/index.php';
    $_SERVER['SCRIPT_FILENAME'] = $root . '/auth/index.php';
    chdir($root . '/auth');
    require $root . '/auth/index.php';
    return true;
}
if (preg_match('#^/(cm|fm)/api/(?!index\.php)#', $u, $m)) {
    $_SERVER['SCRIPT_NAME'] = '/' . $m[1] . '/api/index.php';
    $_SERVER['SCRIPT_FILENAME'] = $root . $_SERVER['SCRIPT_NAME'];
    chdir(dirname($_SERVER['SCRIPT_FILENAME']));
    require $_SERVER['SCRIPT_FILENAME'];
    return true;
}
return false;
PHP);
$log = $ENV . '/server.log';
$srv = proc_open([PHP_BINARY, '-d', 'opcache.enable_cli=0', '-d', 'opcache.enable=0', '-S', "127.0.0.1:$PORT", '-t', $WWW, $ENV . '/router.php'], [0 => ['pipe', 'r'], 1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']], $pipes);
register_shutdown_function(fn() => proc_terminate($srv));
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $PORT); $i++) usleep(100000);

// ---------- 도우미 ----------
$pass = 0;
$fail = 0;
function ok(bool $c, string $w, string $x = ''): void
{
    global $pass, $fail;
    if ($c) { $pass++; echo "  ✓ $w\n"; }
    else { $fail++; echo "  ✗ $w" . ($x !== '' ? "\n      " . mb_substr(preg_replace('/\s+/', ' ', strip_tags($x)), 0, 400) : '') . "\n"; }
}
final class Browser
{
    private string $jar;
    /** @var array<string,string> 프로그램별 csrf */
    private array $csrf = [];
    public function __construct() { $this->jar = tempnam(sys_get_temp_dir(), 'fmjar'); }
    public function req(string $method, string $url, mixed $body = null, bool $json = false, string $app = ''): array
    {
        global $BASE;
        $ch = curl_init(str_starts_with($url, 'http') ? $url : $BASE . $url);
        $h = [];
        if ($json) { $h[] = 'Content-Type: application/json'; if (!empty($this->csrf[$app])) $h[] = 'X-CSRF-Token: ' . $this->csrf[$app]; }
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_COOKIEJAR => $this->jar,
            CURLOPT_COOKIEFILE => $this->jar, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => $h]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $json ? json_encode($body) : http_build_query($body));
        $res = (string)curl_exec($ch);
        $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        preg_match('/^Location:\s*(.+)$/mi', substr($res, 0, $hs), $m);
        return ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'location' => trim($m[1] ?? ''), 'body' => substr($res, $hs)];
    }
    public function get(string $u): array { return $this->req('GET', $u); }
    public function submit(string $page, string $action, array $f): array
    {
        preg_match('/name="csrf" value="([^"]+)"/', $this->get($page)['body'], $m);
        return $this->req('POST', $action, $f + ['csrf' => $m[1] ?? '']);
    }
    public function follow(array $r): array
    {
        for ($i = 0; $i < 10 && $r['location'] !== '' && in_array($r['status'], [301, 302, 303], true); $i++) $r = $this->get($r['location']);
        return $r;
    }
    /** 프로그램 API (JSON). csrf 는 응답에서 받아 둔다. */
    public function api(string $app, string $method, string $path, ?array $body = null): array
    {
        $r = $this->req($method, "/$app/api/v1$path", $body, true, $app);
        $j = json_decode($r['body'], true) ?: [];
        if (isset($j['data']['csrf'])) $this->csrf[$app] = $j['data']['csrf'];
        return ['status' => $r['status'], 'j' => $j, 'raw' => $r['body'], 'd' => $j['data'] ?? null, 'code' => $j['error']['code'] ?? ''];
    }
    /** 화면이 하는 일: /auth/me 에 사람이 없으면 loginUrl 로 가서 통합 로그인을 거쳐 돌아온다. */
    public function enter(string $app): array
    {
        $key = $app === 'cm' ? 'user' : 'me';
        $me = $this->api($app, 'GET', '/auth/me');
        if (!empty($me['d'][$key])) return $me;
        $this->follow($this->get((string)($me['d']['loginUrl'] ?? '/missing')));
        return $this->api($app, 'GET', '/auth/me');
    }
    public function login(string $id, string $pw): array
    {
        return $this->submit('/auth/login', '/auth/login', ['act' => 'login', 'login_id' => $id, 'password' => $pw]);
    }
}
function install_raju(bool $import): array
{
    global $db, $DBNAME;
    $I = new Browser();
    $I->submit('/auth/install/', '/auth/install/', ['act' => 'check']);
    $I->submit('/auth/install/', '/auth/install/', ['act' => 'db', 'host' => $db['host'] . ':' . $db['port'], 'name' => $DBNAME, 'user' => $db['user'], 'pass' => $db['pass'], 'prefix' => 'au_']);
    return $I->submit('/auth/install/', '/auth/install/', $import
        ? ['act' => 'install', 'mode' => 'import', 'site' => '시험교회']
        : ['act' => 'install', 'mode' => 'new', 'site' => '시험교회', 'aname' => '관리자', 'login' => 'admin', 'pw' => 'admin-pass-1', 'pw2' => 'admin-pass-1']);
}
function db_fields(): array
{
    global $db, $DBNAME;
    return ['host' => $db['host'] . ':' . $db['port'], 'name' => $DBNAME, 'user' => $db['user'], 'pass' => $db['pass']];
}
/** 교적 설치 화면 1~3단계 */
function install_cm_head(Browser $I): void
{
    $I->submit('/cm/install/', '/cm/install/', ['act' => 'check']);
    $I->submit('/cm/install/', '/cm/install/', ['act' => 'db', 'prefix' => 'cm_'] + db_fields());
    $I->submit('/cm/install/', '/cm/install/', ['act' => 'church', 'church' => '시험교회', 'unit1' => '공동체', 'unit2' => '소그룹']);
}
/** 재정 설치 화면 1~3단계. 2단계 응답을 돌려준다. */
function install_fm_head(Browser $I): array
{
    $I->submit('/fm/install/', '/fm/install/', ['act' => 'check']);
    $r = $I->submit('/fm/install/', '/fm/install/', ['act' => 'db', 'prefix' => 'fm_', 'cm_prefix' => 'cm_'] + db_fields());
    $I->submit('/fm/install/', '/fm/install/', ['act' => 'church', 'rrn_mode' => 'none']);
    return $r;
}
$P1 = '11111111-1111-1111-1111-111111111111';
$P2 = '22222222-2222-2222-2222-222222222222';
function add_people(): void
{
    global $P1, $P2;
    pdo()->exec("INSERT INTO cm_people (id, name) VALUES ('$P1', '김목사'), ('$P2', '이회계')");
}

// ================= A. 사용 중인 교회 업그레이드 =================
echo "\nA. 업그레이드 (지금 버전 교적·재정 → raju-auth → 새 교적 → 새 재정)\n";
fresh_db();
rcopy($RA . '/server', "$WWW/auth");
place('cm', old_server($CM, 'cm'));
place('fm', old_server($FM, 'fm'));

$I = new Browser();
install_cm_head($I);
$r = $I->submit('/cm/install/', '/cm/install/', ['act' => 'install', 'login' => 'pastor', 'aname' => '김목사', 'pw' => 'pastor-pass-1', 'pw2' => 'pastor-pass-1']);
ok(str_contains($r['body'], '설치가 끝났어요'), '지금 버전 교적 설치', $r['body']);
add_people();
pdo()->exec("UPDATE cm_users SET person_id = '$P1' WHERE login_id = 'pastor'");
$h = fn(string $p) => password_hash($p, PASSWORD_DEFAULT);
$st = pdo()->prepare("INSERT INTO cm_users (login_id, password_hash, name, person_id, status, grade) VALUES (?, ?, ?, ?, '사용', 'C')");
$st->execute(['acct', $h('acct-pass-1'), '이회계', $P2]);
$st->execute(['waiter', $h('waiter-pass-1'), '박대기', null]);
$st->execute(['stopper', $h('stopper-pass-1'), '최정지', null]);

$J = new Browser();
install_fm_head($J);
$r = $J->submit('/fm/install/', '/fm/install/', ['act' => 'install', 'login' => 'pastor', 'pw' => 'pastor-pass-1']);
ok(str_contains($r['body'], '설치가 끝났어요'), '지금 버전 재정 설치 (교적 최고관리자 = 재정 관리자)', $r['body']);
$uid = fn(string $l) => (int)one("SELECT id FROM cm_users WHERE login_id = '$l'");
$ins = pdo()->prepare('INSERT INTO fm_access (cm_user_id, login_id, name, person_id, status, is_admin, can_view_donors) VALUES (?,?,?,?,?,0,?)');
$ins->execute([$uid('acct'), 'acct', '이회계', $P2, '사용', 1]);
$acctAccess = (int)pdo()->lastInsertId();
pdo()->exec("INSERT INTO fm_access_roles (access_id, role) VALUES ($acctAccess, '재정 담당'), ($acctAccess, '감사')");
$ins->execute([$uid('waiter'), 'waiter', '박대기', null, '신청 대기', 0]);
$ins->execute([$uid('stopper'), 'stopper', '최정지', null, '정지', 0]);

ok(install_raju(true)['status'] === 200 && (int)one("SELECT COUNT(*) FROM au_accounts") === 4, 'raju-auth 를 교적 계정으로 시작');

// 교적보다 재정을 먼저 올리면 멈춘다
place('fm', $FM . '/server');
$r = (new Browser())->get('/fm/install/');
ok(str_contains($r['body'], '교적 관리를 먼저 새 버전으로'), '교적을 올리기 전에 재정을 열면 멈추고 안내', $r['body']);
ok((int)one("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fm_access' AND COLUMN_NAME = 'account_id'") === 0, '그때는 재정 구조를 바꾸지 않음');

place('cm', $CM . '/server');
$r = (new Browser())->get('/cm/install/');
ok(!str_contains($r['body'], 'class="err"'), '새 교적 적용', $r['body']);
$r = (new Browser())->get('/fm/install/');
ok(str_contains($r['body'], '데이터베이스를 새 버전으로 바꿨어요') && !str_contains($r['body'], 'class="err"'), '새 재정 적용', $r['body']);
ok((int)one('SELECT COUNT(*) FROM fm_access WHERE account_id IS NULL') === 0, '재정 사용자 모두 통합 로그인 계정과 이어짐');
$g = pdo()->query("SELECT a.login_id, g.status, g.is_manager FROM au_grants g JOIN au_accounts a ON a.id = g.account_id WHERE g.app_code = 'fm'")->fetchAll(PDO::FETCH_UNIQUE);
ok(($g['pastor']['status'] ?? '') === 'active' && ($g['pastor']['is_manager'] ?? 0) == 1 && ($g['acct']['status'] ?? '') === 'active' && ($g['acct']['is_manager'] ?? 1) == 0
    && ($g['waiter']['status'] ?? '') === 'requested' && ($g['stopper']['status'] ?? '') === 'suspended', '승인·대기·정지·재정 관리자가 사용 허가로 옮겨짐', json_encode($g));
ok((int)one("SELECT COUNT(*) FROM au_apps WHERE code = 'fm' AND callback_path = '/fm/api/v1/auth/callback'") === 1, '재정이 프로그램 목록에 등록됨');
(new Browser())->get('/fm/install/');
ok((int)one("SELECT COUNT(*) FROM au_grants WHERE app_code = 'fm'") === 4, '설치 화면을 다시 열어도 그대로');

$A = new Browser();
$A->login('acct', 'acct-pass-1');
$r = $A->enter('fm');
$me = $r['d']['me'] ?? [];
ok(($me['state'] ?? '') === 'active' && in_array('재정 담당', $me['access']['roles'] ?? [], true) && ($me['access']['canViewDonors'] ?? false) === true && ($me['access']['isAdmin'] ?? true) === false,
    '기존 아이디·비밀번호 → 재정 역할·개인별 헌금 열람 그대로', $r['raw']);
ok($A->api('fm', 'GET', '/dashboard')['status'] === 200, '첫 화면 자료');
ok($A->api('fm', 'GET', '/admin/access')['status'] === 403, '재정 관리자가 아니면 역할 화면 불가');
ok($A->enter('cm')['d']['user']['grade'] === 'C', '같은 로그인으로 교적도 (등급 그대로)');

// 비밀번호 재확인·결재 서명은 통합 로그인 비밀번호
$r = $A->api('fm', 'POST', '/auth/reconfirm', ['password' => 'wrong-pass']);
ok($r['status'] === 401 && $r['code'] === 'invalid_login', '틀린 비밀번호는 거절', $r['raw']);
$r = $A->api('fm', 'POST', '/auth/reconfirm', ['password' => 'acct-pass-1']);
ok($r['status'] === 200, '통합 로그인 비밀번호로 재확인', $r['raw']);
$r = $A->api('fm', 'POST', '/vouchers/999999/approve', ['password' => 'wrong-pass', 'rev' => 1]);
ok($r['status'] === 401 && $r['code'] === 'invalid_login', '결재 때도 비밀번호를 확인', $r['raw']);
$r = $A->api('fm', 'POST', '/vouchers/999999/approve', ['password' => 'acct-pass-1', 'rev' => 1]);
ok($r['status'] === 404, '맞으면 결재 처리로 넘어감(없는 문서라 404)', $r['raw']);

$W = new Browser();
$W->login('waiter', 'waiter-pass-1');
$r = $W->get('/auth/login?app=fm&return=/fm/');
ok($r['status'] === 200 && !str_contains($r['location'], '/fm/'), '신청 대기였던 사람은 통합 로그인에서 막힘', $r['body']);

$Pa = new Browser();
$Pa->login('pastor', 'pastor-pass-1');
$r = $Pa->enter('fm');
ok(($r['d']['me']['access']['isAdmin'] ?? false) === true && ($r['d']['me']['state'] ?? '') === 'active', '재정 관리자 그대로', $r['raw']);
$r = $Pa->api('fm', 'GET', '/admin/access');
$items = array_column($r['d']['items'] ?? [], null, 'loginId');
ok(($items['stopper']['status'] ?? '') === '정지' && ($items['acct']['status'] ?? '') === '사용', '역할 화면에 정지 표시', $r['raw']);

// 통합 로그인에서 재정 사용을 정지하면 바로 끝남
$aid = (int)one("SELECT id FROM au_accounts WHERE login_id = 'acct'");
$Pa->submit("/auth/admin/account?id=$aid", "/auth/admin/account?id=$aid", ['act' => 'grant_suspend', 'app' => 'fm']);
$r = $A->api('fm', 'GET', '/dashboard');
ok($r['status'] === 401, '사용 정지 → 재정에서 바로 끝남', $r['raw']);
$Pa->api('fm', 'GET', '/admin/access');
ok((int)one("SELECT can_view_donors FROM fm_access WHERE id = $acctAccess") === 0 && one("SELECT status FROM fm_access WHERE id = $acctAccess") === '정지', '역할 화면을 열면 정지로 맞추고 개인별 헌금 열람을 끔');
$Pa->submit("/auth/admin/account?id=$aid", "/auth/admin/account?id=$aid", ['act' => 'grant_active', 'app' => 'fm']);
$A->login('acct', 'acct-pass-1');
$r = $A->enter('fm');
ok(($r['d']['me']['state'] ?? '') === 'active' && in_array('재정 담당', $r['d']['me']['access']['roles'] ?? [], true) && ($r['d']['me']['access']['canViewDonors'] ?? true) === false, '다시 허가하면 역할은 그대로, 열람은 꺼진 채', $r['raw']);

// 보안 수준 2, 한 곳 로그아웃
pdo()->exec("UPDATE au_sessions SET l2_active_at = NOW() - INTERVAL 31 MINUTE WHERE account_id = $aid");
$r = $A->api('fm', 'GET', '/dashboard');
ok($r['status'] === 401 && $r['code'] === 'reauth' && str_contains($r['j']['error']['url'] ?? '', 'app=fm'), '30분 쓰지 않으면 비밀번호 재확인', $r['raw']);
$Pa->api('fm', 'POST', '/auth/logout', []);
$Pa->submit('/auth/logout', '/auth/logout', []);
$r = $Pa->api('cm', 'GET', '/auth/me');
ok(array_key_exists('user', $r['d'] ?? []) && $r['d']['user'] === null, '재정에서 로그아웃 → 통합 로그인 로그아웃 → 교적도 끝', $r['raw']);

// ================= B. 새로 설치 =================
echo "\nB. 새로 설치 (raju-auth → 교적 → 재정)\n";
fresh_db();
foreach (['auth', 'cm', 'fm'] as $d) rrmdir("$WWW/$d");
rcopy($RA . '/server', "$WWW/auth");
place('cm', $CM . '/server');
place('fm', $FM . '/server');
ok(str_contains(install_raju(false)['body'], '설치가 끝났습니다'), 'raju-auth 설치');
$I = new Browser();
install_cm_head($I);
$r = $I->submit('/cm/install/', '/cm/install/', ['act' => 'install', 'au_prefix' => 'au_', 'auth_url' => '/auth']);
ok(str_contains($r['body'], '설치가 끝났어요'), '교적 설치', $r['body']);
add_people();
$J = new Browser();
install_fm_head($J);
$r = $J->submit('/fm/install/', '/fm/install/', ['act' => 'install', 'au_prefix' => 'zz_', 'auth_url' => '/auth']);
ok(str_contains(html_entity_decode($r['body'], ENT_QUOTES), "표 앞글자 'zz_')를 찾지 못했어요"), '틀린 앞글자면 설치하지 않고 안내', $r['body']);
ok((int)one("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'fm\\_%'") === 0, '그때는 재정 표가 남지 않음');
$r = $J->submit('/fm/install/', '/fm/install/', ['act' => 'install', 'au_prefix' => 'au_', 'auth_url' => '/auth']);
ok(str_contains($r['body'], '설치가 끝났어요'), '재정 설치 (통합 로그인 연결)', $r['body']);

$A = new Browser();
$A->login('admin', 'admin-pass-1');
$r = $A->enter('fm');
$me = $r['d']['me'] ?? [];
ok(($me['state'] ?? '') === 'active' && ($me['access']['isAdmin'] ?? false) === true && ($me['access']['roles'] ?? null) === [] && ($me['access']['canViewDonors'] ?? true) === false,
    '최고관리자는 재정 관리자로 들어오고, 역할·개인별 헌금 열람은 자동이 아님', $r['raw']);
$myId = (int)one("SELECT id FROM fm_access WHERE login_id = 'admin'");
$A->api('fm', 'POST', '/auth/reconfirm', ['password' => 'admin-pass-1']);
$r = $A->api('fm', 'POST', "/admin/access/$myId", ['roles' => ['재정 담당'], 'canViewDonors' => true]);
ok($r['status'] === 200, '자신에게 역할을 줌', $r['raw']);
ok((int)one("SELECT COUNT(*) FROM fm_access_log WHERE action = '개인별 헌금 열람 지정'") === 1, '자신에게 열람을 켜면 기록이 남음');

$N = new Browser();
$N->submit('/auth/signup', '/auth/signup', ['login_id' => 'newbie', 'name' => '이회계', 'password' => 'newbie-pass-1', 'password2' => 'newbie-pass-1', 'member' => '1']);
$nid = (int)one("SELECT id FROM au_accounts WHERE login_id = 'newbie'");
$A->submit("/auth/admin/account?id=$nid", "/auth/admin/account?id=$nid", ['act' => 'member_verify', 'person_id' => $P2]);
$A->submit("/auth/admin/account?id=$nid", "/auth/admin/account?id=$nid", ['act' => 'grant_active', 'app' => 'fm']);
$r = $N->enter('fm');
ok(($r['d']['me']['state'] ?? '') === 'pending', '사용 허가를 받고 처음 들어오면 역할 대기', $r['raw']);
ok($N->api('fm', 'GET', '/dashboard')['status'] === 403, '역할 전에는 자료를 받지 못함');
$r = $A->api('fm', 'GET', '/admin/access');
$items = array_column($r['d']['items'] ?? [], null, 'loginId');
ok(($items['newbie']['status'] ?? '') === '신청 대기' && ($items['newbie']['accountId'] ?? 0) === $nid && ($items['newbie']['linked'] ?? false) === true, '역할 화면의 역할 대기에 나타남', $r['raw']);
$r = $A->api('fm', 'POST', '/admin/access/' . $items['newbie']['id'], ['roles' => ['재정 담당']]);
ok($r['status'] === 200, '역할을 정함', $r['raw']);
$r = $N->api('fm', 'GET', '/auth/me');
ok(($r['d']['me']['state'] ?? '') === 'active' && ($r['d']['me']['access']['canViewDonors'] ?? false) === true && $N->api('fm', 'GET', '/dashboard')['status'] === 200, '바로 씀 (재정 담당은 열람 기본 켜짐)', $r['raw']);

// 교인 연결이 없으면 일반 사용자는 재정을 못 쓴다
$A->submit("/auth/admin/account?id=$nid", "/auth/admin/account?id=$nid", ['act' => 'person_link', 'person_id' => '']);
$r = $N->api('fm', 'GET', '/auth/me');
ok(($r['d']['me']['state'] ?? '') === 'nolink', '교적 연결을 풀면 연결 안내', $r['raw']);

// 체험 계정
$A->submit('/auth/admin/settings', '/auth/admin/settings', ['act' => 'demo_on']);
$D = new Browser();
$D->login('demo', '1234');
$r = $D->enter('fm');
ok(($r['d']['me']['demo'] ?? false) === true && ($r['d']['me']['state'] ?? '') === 'active', '체험 계정은 재정 체험 모드', $r['raw']);
ok($D->api('fm', 'GET', '/dashboard')['status'] === 200 && $D->api('fm', 'GET', '/admin/access')['status'] === 200, '체험 자료를 봄');
$r = $D->api('fm', 'POST', '/auth/reconfirm', ['password' => '1234']);
ok($r['status'] === 403 && $r['code'] === 'demo_readonly', '체험 계정은 쓰기 불가', $r['raw']);
ok((int)one("SELECT COUNT(*) FROM fm_access WHERE login_id = 'demo'") === 0, '체험 계정은 진짜 표에 남지 않음');

foreach (['auth', 'cm', 'fm'] as $d) {
    $err = @file_get_contents("$WWW/$d/data/app.log") ?: '';
    ok($err === '', "$d 서버 오류 기록 없음", $err);
}

echo "\n통과 $pass · 실패 $fail\n";
exit($fail ? 1 : 0);
