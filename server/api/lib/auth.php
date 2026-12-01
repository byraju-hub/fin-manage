<?php
declare(strict_types=1);

// 통합 로그인: 계정·비밀번호·재정 사용 허가는 raju-auth 가 맡는다. 재정에는 로그인 화면이 없다.
// 재정이 정하는 것은 역할(fm_access_roles)과 개인별 헌금 열람(fm_access.can_view_donors)이다.
// 재정 관리자 = raju-auth 의 재정 책임자(최고관리자 포함). 관리자라고 해서 개인별 헌금이 자동으로 보이지는 않는다.
// 30분 동안 쓰지 않으면 비밀번호를 다시 묻는 것은 raju-auth 의 보안 수준 2가 맡는다.
//
// 상태(state): active 사용 / pending 역할 지정 대기 / suspended 정지 / nolink 교인과 연결 안 됨

const SESSION_LIFETIME_SECONDS = 12 * 3600; // 재정 세션 파일 보관 시간. 실제 로그인 유지는 raju-auth 가 정한다.
const FM_ROLES = ['재정 담당', '재정위원장', '담임목사', '계수 위원', '감사', '열람'];
const FM_DONOR_ROLES = ['재정 담당', '재정위원장', '담임목사', '감사']; // 개인별 헌금 열람 스위치를 켤 수 있는 역할 (열람·계수 위원은 불가)

function session_boot(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) return;
    // 같은 도메인의 다른 프로그램(/cm, /dm)과 쿠키가 섞이지 않도록 이 사이트 폴더(예: /fm)에만 쿠키를 보낸다.
    $base = fm_site_base();
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $dir = FM_DATA . '/sessions';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    if (is_dir($dir) && is_writable($dir)) session_save_path($dir);
    ini_set('session.gc_maxlifetime', (string)SESSION_LIFETIME_SECONDS);
    session_name('fm_sid');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => $base === '' ? '/' : $base,
        'secure' => $https,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function csrf_token(): string
{
    session_boot();
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}

function is_unsafe_method(): bool
{
    return !in_array(req_method(), ['GET', 'HEAD', 'OPTIONS'], true);
}

/** 다른 사이트에서 보낸 요청이면 막는다 (Origin 의 주소가 이 사이트와 다를 때). */
function check_origin(): void
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin === '') return;
    $oh = strtolower((string)parse_url($origin, PHP_URL_HOST));
    $hh = strtolower(preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
    if ($oh !== $hh) json_fail('forbidden_origin', '허용되지 않는 요청입니다.', 403);
}

function verify_csrf(): void
{
    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    $have = $_SESSION['csrf'] ?? '';
    if ($have === '' || !is_string($sent) || !hash_equals($have, $sent)) {
        json_fail('csrf', '페이지가 오래되었습니다. 새로고침한 뒤 다시 시도해 주세요.', 403);
    }
}

/** 로그인이 안 되었을 때 raju-auth 가 알려 준 이유와 보낼 주소 */
function auth_failure(?array $set = null): ?array
{
    static $f = null;
    if ($set !== null) $f = $set;
    return $f;
}

/**
 * 로그인한 계정과 재정 사용 정보. 요청마다 raju-auth 에 "지금도 로그인되어 있고 재정을 써도 되는가"를 확인한다.
 * 'cm' 은 사람 정보(raju-auth 계정 번호·아이디·이름·교적 교인 번호)다.
 * @return array{cm: array<string, mixed>, access: ?array<string, mixed>, roles: string[], state: string}|null
 */
function current_account(bool $fresh = false): ?array
{
    static $a = false;
    if ($fresh) $a = false; // 로그인 직후처럼 같은 요청 안에서 계정이 바뀐 경우 다시 읽는다
    if ($a !== false) return $a;
    session_boot();
    $state = $_SESSION['raju_auth'] ?? null;
    if (!is_array($state)) return $a = null;
    $r = ra()->check($state, 0, fm_app_home());
    if (!$r['ok']) {
        auth_failure($r);
        if ($r['reason'] === 'login' || $r['reason'] === 'forbidden') unset($_SESSION['raju_auth'], $_SESSION['demo'], $_SESSION['reconfirm_at']);
        return $a = null;
    }
    $acct = $r['account'];
    $pid = $acct['person_id'] !== null && val('SELECT 1 FROM ' . cmt('people') . ' WHERE id = ?', [$acct['person_id']]) ? $acct['person_id'] : null;
    $u = ['id' => $acct['id'], 'login_id' => $acct['login_id'], 'name' => $acct['name'], 'person_id' => $pid, 'is_demo' => $acct['is_demo'] ? 1 : 0];
    if ($acct['is_demo']) { // 통합 로그인의 체험 계정 → 재정 체험 모드
        fm_demo_on(true); // 이 요청의 모든 질의는 가짜 자료 표를 본다
        demo_ensure();
        $_SESSION['demo'] = 1;
        return $a = demo_account($u);
    }
    unset($_SESSION['demo']);
    fm_demo_on(false);
    $acc = access_for($u, (bool)$acct['is_manager']);
    $roles = array_column(rows('SELECT role FROM ' . t('access_roles') . ' WHERE access_id = ?', [$acc['id']]), 'role');
    return $a = ['cm' => $u, 'access' => $acc, 'roles' => $roles, 'state' => account_state($u, $acc)];
}

/**
 * raju-auth 계정의 재정 줄을 찾거나 만들고, 아이디·이름·교인·관리자 표시를 맞춘다.
 * 처음 들어온 사람은 '신청 대기'(역할 지정 대기)로 만든다. 재정 관리자(책임자)는 바로 '사용'이다.
 */
function access_for(array $u, bool $isAdmin): array
{
    $row = row('SELECT * FROM ' . t('access') . ' WHERE account_id = ?', [$u['id']]);
    if (!$row) {
        $old = row('SELECT * FROM ' . t('access') . ' WHERE login_id = ? AND account_id IS NULL', [$u['login_id']]);
        if ($old) q('UPDATE ' . t('access') . ' SET account_id = ? WHERE id = ?', [$u['id'], $old['id']]);
        else q('INSERT IGNORE INTO ' . t('access') . " (account_id, login_id, name, person_id, status, is_admin, reason) VALUES (?,?,?,?,?,?,'')",
            [$u['id'], $u['login_id'], $u['name'], $u['person_id'], $isAdmin ? '사용' : '신청 대기', $isAdmin ? 1 : 0]);
        $row = row('SELECT * FROM ' . t('access') . ' WHERE account_id = ?', [$u['id']]);
    }
    $status = $row['status'];
    if ($isAdmin) $status = '사용';
    elseif ($status === '정지') { // 통합 로그인에서 사용 정지를 풀고 다시 들어온 경우: 역할이 있으면 사용, 없으면 지정 대기
        $status = val('SELECT 1 FROM ' . t('access_roles') . ' WHERE access_id = ?', [$row['id']]) ? '사용' : '신청 대기';
    }
    $new = ['login_id' => $u['login_id'], 'name' => $u['name'], 'person_id' => $u['person_id'], 'status' => $status, 'is_admin' => $isAdmin ? 1 : 0];
    foreach ($new as $k => $v) {
        if ((string)$row[$k] !== (string)$v) {
            q('UPDATE ' . t('access') . ' SET login_id = ?, name = ?, person_id = ?, status = ?, is_admin = ? WHERE id = ?', [...array_values($new), $row['id']]);
            return array_merge($row, $new);
        }
    }
    return $row;
}

function account_state(array $u, array $acc): string
{
    $isAdmin = (int)$acc['is_admin'] === 1;
    if (($u['person_id'] === null || $u['person_id'] === '') && !$isAdmin) return 'nolink'; // 결재선·담당자는 교인 단위라 연결이 필요 (재정 관리자는 예외)
    return match ($acc['status']) {
        '사용' => 'active',
        '정지' => 'suspended',
        default => 'pending',
    };
}

/** 로그인을 요구한다. 변경 요청이면 CSRF 토큰도 확인한다. 재정 사용(active)까지 필요하면 $needActive. */
function require_account(bool $needActive = true): array
{
    check_origin();
    $a = current_account();
    if (!$a) {
        $f = auth_failure();
        json_fail(($f['reason'] ?? '') === 'reauth' ? 'reauth' : 'unauthorized', $f['message'] ?? '로그인이 필요합니다.', 401,
            ['url' => $f['url'] ?? ra()->loginUrl(fm_app_home()), 'reason' => $f['reason'] ?? 'login']);
    }
    if (is_unsafe_method()) verify_csrf();
    if ($needActive && $a['state'] !== 'active') json_fail('no_access', '재정 역할이 아직 정해지지 않았습니다.', 403);
    return $a;
}

/** 통합 로그인(raju-auth) 비밀번호가 맞는지 확인한다. 틀리면 요청을 끝낸다. (결재 서명, 중요한 작업 전 재확인) */
function require_password(string $pw): void
{
    switch (ra()->verifyPassword($_SESSION['raju_auth'] ?? null, $pw)) {
        case 'ok': return;
        case 'throttled': json_fail('throttled', '여러 번 틀려서 잠시 막았습니다. 15분 뒤에 다시 시도해 주세요.', 429);
        case 'login': json_fail('unauthorized', '로그인이 끝났습니다. 다시 로그인해 주세요.', 401, ['url' => ra()->loginUrl(fm_app_home()), 'reason' => 'login']);
        default: json_fail('invalid_login', '비밀번호가 맞지 않습니다.', 401);
    }
}

function is_admin_account(array $a): bool
{
    return $a['access'] && (int)$a['access']['is_admin'] === 1;
}

function has_role(array $a, string ...$roles): bool
{
    return (bool)array_intersect($roles, $a['roles']);
}

/** 재정 관리자만 (재정 사용 승인·역할·설정) */
function require_admin(): array
{
    $a = require_account();
    // 체험 계정은 설정 화면을 '보기만' 할 수 있다(쓰기는 demo_guard 가 막고, 읽는 표는 가짜 자료 표다).
    if (!is_admin_account($a) && !(!empty($a['demo']) && !is_unsafe_method())) json_fail('forbidden', '재정 관리자만 할 수 있습니다.', 403);
    return $a;
}

/** 지정한 역할 중 하나가 있어야 한다. (재정 관리자라고 해서 재정 업무 권한이 자동으로 생기지는 않는다.) */
function require_role(string ...$roles): array
{
    $a = require_account();
    if (!has_role($a, ...$roles)) json_fail('forbidden', '이 작업을 할 권한이 없습니다.', 403);
    return $a;
}

/** 개인별 헌금·주민번호 같은 민감 자료를 볼 수 있는가. 서버가 요청마다 다시 계산한다. */
function can_view_donors(array $a): bool
{
    return $a['access'] && (int)$a['access']['can_view_donors'] === 1 && has_role($a, ...FM_DONOR_ROLES);
}

/** 화면이 쓰는 내 정보. 비밀번호 관련 값은 절대 넣지 않는다. */
function account_payload(array $a): array
{
    $acc = $a['access'];
    return [
        'state' => $a['state'],
        'demo' => !empty($a['demo']),
        'user' => ['loginId' => $a['cm']['login_id'], 'name' => $a['cm']['name'], 'personId' => $a['cm']['person_id']],
        'access' => $acc ? [
            'status' => $acc['status'],
            'isAdmin' => (int)$acc['is_admin'] === 1,
            'roles' => $a['roles'],
            'canViewDonors' => can_view_donors($a),
            'requestedAt' => substr((string)$acc['requested_at'], 0, 10),
        ] : null,
    ];
}

/** 접속 기록. 기록이 실패해도 본 작업은 막지 않되, 실패는 app.log 에 남긴다. */
function audit(string $action, string $target = '', ?array $acct = null): void
{
    try {
        $a = $acct ?? current_account();
        q(
            'INSERT INTO ' . t('access_log') . ' (access_id, who, action, target, ip) VALUES (?,?,?,?,?)',
            [$a['access']['id'] ?? null, mb_substr((string)($a['cm']['name'] ?? ''), 0, 50), mb_substr($action, 0, 40), mb_substr($target, 0, 200), client_ip()]
        );
    } catch (Throwable $e) {
        fm_log('error', 'audit: ' . $e->getMessage());
    }
}

/** 중요한 동작(권한 변경 등) 전에 최근 10분 안에 비밀번호를 다시 확인했는가. 설정에서 끌 수 있다. */
function require_reconfirm(): void
{
    $sec = json_decode((string)val('SELECT security FROM ' . t('settings') . ' WHERE id = 1'), true) ?: [];
    if (empty($sec['reconfirm'])) return;
    if (time() - (int)($_SESSION['reconfirm_at'] ?? 0) > 600) {
        json_fail('reconfirm', '중요한 작업이라 비밀번호를 한 번 더 확인합니다.', 403);
    }
}

/** 재정 기준 자료를 고칠 수 있는 사람: 재정 관리자 또는 재정 담당 */
function require_staff(): array
{
    $a = require_account();
    if (!is_admin_account($a) && !has_role($a, '재정 담당')) json_fail('forbidden', '재정 관리자 또는 재정 담당만 할 수 있습니다.', 403);
    return $a;
}

/** 변경 기록 (수정 전후 값) */
function change_log(string $entity, string|int $id, string $field, mixed $before, mixed $after, string $note = ''): void
{
    $a = current_account();
    $enc = fn($v) => $v === null ? null : (is_scalar($v) ? (string)$v : json_encode($v, JSON_UNESCAPED_UNICODE));
    q(
        'INSERT INTO ' . t('change_log') . ' (by_access_id, by_name, entity, entity_id, field, before_value, after_value, note) VALUES (?,?,?,?,?,?,?,?)',
        [$a['access']['id'] ?? null, mb_substr((string)($a['cm']['name'] ?? ''), 0, 50), $entity, (string)$id, $field, $enc($before), $enc($after), $note === '' ? null : mb_substr($note, 0, 255)]
    );
}

/** 개인별 헌금이 아닌 합계 보고서를 볼 수 있는가 */
function can_see_totals(array $a): bool
{
    return has_role($a, '재정 담당', '재정위원장', '담임목사', '감사', '열람');
}

/** 날짜가 속한 회계연도(없으면 null) */
function fiscal_year_of(string $date): ?int
{
    $y = val('SELECT year FROM ' . t('fiscal_years') . ' WHERE ? BETWEEN start_date AND end_date ORDER BY year DESC LIMIT 1', [$date]);
    return $y === false || $y === null ? null : (int)$y;
}

/** 월 마감이 끝난 달인가. 마감된 달의 헌금·거래는 만들거나 고칠 수 없다. */
function month_closed(string $date): bool
{
    return (int)val('SELECT COUNT(*) FROM ' . t('closings') . ' WHERE period = ? AND reopened_at IS NULL', [substr($date, 0, 7)]) > 0;
}

function require_month_open(string $date): void
{
    if (month_closed($date)) json_fail('month_closed', substr($date, 0, 7) . ' 월은 마감되어 고칠 수 없습니다. 마감을 푼 뒤에 다시 시도해 주세요.', 409);
}
