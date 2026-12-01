<?php
declare(strict_types=1);

// raju-auth(통합 로그인) 연결. 계정·비밀번호·사용 허가는 raju-auth 가 맡고, 재정은 역할과 개인별 헌금 열람만 정한다.
// 재정 관리자 = raju-auth 의 재정 책임자(최고관리자는 모든 프로그램의 책임자).
// fm_ra_* 함수는 PDO 와 앞글자만 받는다. 설치 화면과 마이그레이션(설정 파일이 아직 없을 때)에서도 쓴다.

require_once __DIR__ . '/raju-auth-client.php';

/** 이 프로그램이 따르는 연결 규칙의 최소 버전 (3: 비밀번호 확인) */
const FM_RA_MIN_CONTRACT = 3;
const FM_RA_APP = 'fm';

/** raju-auth 표 앞글자와 주소. 설치 화면이 meta 에 적어 둔다. 없으면 au_ · /auth */
function fm_ra_settings(PDO $pdo, string $p): array
{
    $c = [];
    try {
        $st = $pdo->prepare("SELECT v FROM `{$p}meta` WHERE k = 'raju_auth'");
        $st->execute();
        $c = json_decode((string)$st->fetchColumn(), true) ?: [];
    } catch (Throwable) {
    }
    // 처음 설치할 때는 meta 에 적기 전에 마이그레이션이 돌므로 설치 화면이 정한 값을 쓴다.
    if (!$c && isset($GLOBALS['fm_ra_install'])) $c = $GLOBALS['fm_ra_install'];
    $prefix = (string)($c['prefix'] ?? 'au_');
    $url = (string)($c['url'] ?? '/auth');
    if (!preg_match('/^[a-z][a-z0-9]{0,14}_$/', $prefix)) $prefix = 'au_';
    if (!RajuAuthClient::isSafePath($url)) $url = '/auth';
    return ['prefix' => $prefix, 'url' => rtrim($url, '/')];
}

function fm_ra_save_settings(PDO $pdo, string $p, string $prefix, string $url): void
{
    $pdo->prepare("INSERT INTO `{$p}meta` (k, v) VALUES ('raju_auth', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)")
        ->execute([json_encode(['prefix' => $prefix, 'url' => rtrim($url, '/')])]);
}

/** raju-auth 가 같은 DB 에 맞는 버전으로 있는지. 문제가 있으면 안내 글, 없으면 빈 글. */
function fm_ra_problem(PDO $pdo, string $auPrefix): string
{
    $d = RajuAuthClient::detect($pdo, $auPrefix);
    if (!$d['installed']) return "이 데이터베이스에서 raju-auth(통합 로그인, 표 앞글자 '{$auPrefix}')를 찾지 못했어요. 재정은 raju-auth 가 먼저 설치되어 있어야 해요.";
    if ($d['contract'] < FM_RA_MIN_CONTRACT) return "raju-auth 의 연결 규칙 버전이 {$d['contract']} 이에요. 재정은 " . FM_RA_MIN_CONTRACT . ' 이상이 필요하니 raju-auth 를 새 버전으로 올리고 /install/ 을 한 번 열어 주세요.';
    return '';
}

/**
 * 재정 사용자(fm_access)를 raju-auth 계정과 잇는다. 교적 계정 번호(cm_user_id)로 교적이 이어 둔 계정을 따라가고,
 * 없으면 아이디가 같은 계정과 잇는다. 몇 번 불러도 결과가 같다. @return int 이은 수
 */
function fm_ra_link_accounts(PDO $pdo, string $fm, string $cm, string $au): int
{
    $c = 'COLLATE utf8mb4_unicode_ci';
    $taken = "NOT EXISTS (SELECT 1 FROM (SELECT account_id FROM `{$fm}access` WHERE account_id IS NOT NULL) x WHERE x.account_id = %s)";
    $n = $pdo->exec("UPDATE `{$fm}access` f
        JOIN `{$cm}users` u ON u.id = f.cm_user_id AND u.login_id $c = f.login_id $c
        SET f.account_id = u.account_id
        WHERE f.account_id IS NULL AND u.account_id IS NOT NULL AND " . sprintf($taken, 'u.account_id'));
    $n += $pdo->exec("UPDATE `{$fm}access` f
        JOIN `{$au}accounts` a ON a.login_id $c = f.login_id $c AND a.is_demo = 0
        SET f.account_id = a.id
        WHERE f.account_id IS NULL AND " . sprintf($taken, 'a.id'));
    return $n;
}

/**
 * 재정의 사용 승인(fm_access)을 raju-auth 의 재정 사용 허가로 옮긴다 (처음 한 번).
 * 사용 → 허가, 신청 대기 → 신청, 정지 → 정지. 재정 관리자는 재정 책임자가 된다.
 */
function fm_ra_copy_grants(PDO $pdo, string $fm, string $au): int
{
    return $pdo->exec("INSERT IGNORE INTO `{$au}grants` (account_id, app_code, status, is_manager, requested_at, decided_at)
        SELECT f.account_id, '" . FM_RA_APP . "',
               CASE f.status WHEN '사용' THEN 'active' WHEN '정지' THEN 'suspended' ELSE 'requested' END,
               IF(f.status = '사용' AND f.is_admin = 1, 1, 0), f.requested_at, f.decided_at
          FROM `{$fm}access` f WHERE f.account_id IS NOT NULL");
}

/** 재정을 raju-auth 프로그램 목록에 등록한다. $base 는 재정 폴더 주소(예: /fm) */
function fm_ra_register(PDO $pdo, string $au, string $base): void
{
    RajuAuthClient::register($pdo, $au, [
        'code' => FM_RA_APP,
        'name' => '재정 관리',
        'base_path' => $base . '/',
        'callback_path' => $base . '/api/v1/auth/callback',
        'required_level' => 2,
        'signup_mode' => 'approval',
        'sort_order' => 30,
        'version' => defined('FM_VERSION') ? FM_VERSION : '',
    ]);
}

// ===== API 안에서 쓰는 것 (설정 파일이 있을 때) =====

function ra_settings(): array
{
    static $s = null;
    // 체험 모드에서도 진짜 meta 를 읽는다 (t() 를 거치지 않는다)
    return $s ??= fm_ra_settings(db(), (string)fm_config()['prefix']);
}

function ra(): RajuAuthClient
{
    static $c = null;
    return $c ??= new RajuAuthClient(db(), ['app' => FM_RA_APP, 'prefix' => ra_settings()['prefix'], 'auth_url' => ra_settings()['url']]);
}

/** 재정 화면의 첫 주소 (예: /fm/) */
function fm_app_home(): string
{
    return fm_site_base() . '/';
}
