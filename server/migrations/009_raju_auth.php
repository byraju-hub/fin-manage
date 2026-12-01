<?php
declare(strict_types=1);

// raju-auth(통합 로그인)로 전환. 계정·비밀번호·사용 허가는 raju-auth 가 맡고, fm_access 는 역할과 개인별 헌금 열람만 둔다.
//  1) raju-auth(연결 규칙 3 이상)와 새 버전 교적(cm_users.account_id)이 있는지 먼저 확인한다. 없으면 아무것도 바꾸지 않고 멈춘다.
//  2) fm_access 에 raju-auth 계정 번호(account_id)를 더하고, 교적이 이어 둔 계정(없으면 같은 아이디)과 잇는다.
//     cm_user_id 열은 한 버전 동안 남겨 둔다(되돌리기용). 결재·기록은 access 번호를 가리키므로 그대로다.
//  사용 승인을 raju-auth 로 옮기는 일과 프로그램 등록은 설치 화면이 한다(폴더 주소가 필요해서).

require_once dirname(__DIR__) . '/api/lib/rajuauth.php';

/** 설치 화면이 알려 주는 교적 표 앞글자 (처음 설치할 때) 또는 설정 파일의 값 */
$cmPrefixOf = function (): string {
    if (isset($GLOBALS['fm_cm_prefix'])) return $GLOBALS['fm_cm_prefix'];
    $f = dirname(__DIR__) . '/data/config.php';
    return is_file($f) ? (string)((require $f)['cm_prefix'] ?? 'cm_') : 'cm_';
};

return [
    function (PDO $pdo, string $p) use ($cmPrefixOf): void {
        $why = fm_ra_problem($pdo, fm_ra_settings($pdo, $p)['prefix']);
        if ($why !== '') throw new RuntimeException($why);
        $cm = $cmPrefixOf();
        $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = \'account_id\'');
        $st->execute([$cm . 'users']);
        if (!(int)$st->fetchColumn()) throw new RuntimeException('교적 관리를 먼저 새 버전으로 올리고 교적의 /install/ 을 한 번 열어 주세요. (교적 계정이 통합 로그인과 이어져야 재정도 이어집니다.)');
    },
    "ALTER TABLE `{p}access` ADD COLUMN account_id INT UNSIGNED NULL AFTER id, ADD UNIQUE KEY uniq_account (account_id)",
    "ALTER TABLE `{p}access` MODIFY cm_user_id INT UNSIGNED NULL",
    function (PDO $pdo, string $p) use ($cmPrefixOf): void {
        fm_ra_link_accounts($pdo, $p, $cmPrefixOf(), fm_ra_settings($pdo, $p)['prefix']);
    },
];
