<?php
declare(strict_types=1);

// 로그인 상태, raju-auth 입장권 받기, 로그아웃, 비밀번호 재확인.
// 로그인·가입·비밀번호 변경·재정 사용 허가는 raju-auth(통합 로그인)가 맡는다.

/** 같은 호스팅의 다른 프로그램 바로가기: 이 사이트 폴더의 형제 폴더 이름 (예: /fm 옆의 cm). 빈 값이면 링크를 보이지 않는다. */
function app_links(): array
{
    $v = json_decode((string)val('SELECT v FROM ' . t('meta') . " WHERE k = 'app_links'"), true);
    return (is_array($v) ? $v : []) + ['cm' => 'cm', 'dm' => ''];
}

route('GET', '/auth/me', function () {
    check_origin();
    $a = current_account();
    $csrf = csrf_token();
    $ci = json_decode((string)val('SELECT church FROM ' . t('settings') . ' WHERE id = 1'), true) ?: [];
    $church = (string)($ci['name'] ?? '');
    // 개인정보 처리방침(로그인 전에도 보임)에 쓰는 연락처: 교적(church_info)의 책임자 이름·연락처를 먼저, 없으면 재정에 복사된 교회 정보
    $cmc = fm_cm_church(db(), fm_config()['cm_prefix'] ?? 'cm_');
    $contact = [
        'officer' => (string)(($cmc['privacyOfficer'] ?? '') ?: ($cmc['pastorName'] ?? '') ?: ($ci['pastorName'] ?? '')),
        'phone' => (string)(($cmc['privacyPhone'] ?? '') ?: ($cmc['phone'] ?? '') ?: ($ci['phone'] ?? '')),
        'email' => (string)(($cmc['privacyEmail'] ?? '') ?: ($cmc['email'] ?? '') ?: ($ci['email'] ?? '')),
        'address' => (string)($cmc['address'] ?? ($ci['address'] ?? '')),
    ];
    $home = fm_app_home();
    $f = auth_failure();
    json_out(['church' => $church, 'contact' => $contact, 'policyVersion' => FM_POLICY_VERSION, 'ocrEnabled' => ocr_enabled(), 'csrf' => $csrf, 'links' => app_links(),
        'loginUrl' => $f['url'] ?? ra()->loginUrl($home), 'loginReason' => $f['reason'] ?? 'login', 'loginMessage' => $f['message'] ?? '',
        'authHome' => ra()->homeUrl(), 'passwordUrl' => ra()->passwordUrl($home),
        'me' => $a ? account_payload($a) : null]);
});

// raju-auth 가 보낸 1회용 입장권을 받는 주소 (raju-auth 에 callback_path 로 등록되어 있다).
route('GET', '/auth/callback', function () {
    session_boot();
    $r = ra()->redeem((string)($_GET['t'] ?? ''));
    if (!$r['ok']) {
        header('Location: ' . $r['url'], true, 303);
        exit;
    }
    session_regenerate_id(true); // 세션 고정 공격 방지
    $_SESSION = ['raju_auth' => $r['state'], 'csrf' => bin2hex(random_bytes(32))];
    $a = current_account(true);
    if ($a) {
        if (empty($a['demo'])) q('UPDATE ' . t('access') . ' SET last_login_at = NOW() WHERE id = ?', [$a['access']['id']]); // 체험 계정은 실제 표에 아무것도 쓰지 않는다
        audit('로그인', '', $a);
    }
    header('Cache-Control: no-store');
    header('Location: ' . ra()->safeReturn((string)($_GET['r'] ?? '')), true, 303);
    exit;
});

// 재정 세션을 지우고, 모든 프로그램에서 로그아웃하도록 raju-auth 로그아웃 주소를 돌려준다.
route('POST', '/auth/logout', function () {
    check_origin();
    session_boot();
    if (current_account()) verify_csrf();
    audit('로그아웃');
    $_SESSION = [];
    session_destroy();
    json_out(['url' => ra()->logoutUrl()]);
});

/** 비밀번호 다시 확인 (통합 로그인 비밀번호). 맞으면 10분 동안 중요한 작업을 할 수 있다. */
route('POST', '/auth/reconfirm', function () {
    require_account();
    $pw = (string)(body()['password'] ?? '');
    if ($pw === '' || strlen($pw) > 200) json_fail('invalid', '비밀번호를 입력해 주세요.', 422);
    require_password($pw);
    $_SESSION['reconfirm_at'] = time();
    json_out(null);
});
