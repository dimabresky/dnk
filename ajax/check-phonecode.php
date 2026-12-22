<?
use Bitrix\Main\UserPhoneAuthTable;

include_once('const.php');
require($_SERVER['DOCUMENT_ROOT'].'/bitrix/modules/main/include/prolog_before.php');
global $DB;

$phoneNumber = UserPhoneAuthTable::normalizePhoneNumber($_POST['USER_PHONE_NUMBER'] ?? '');
$smsCode = $_POST['SMS_CODE'] ?? '';
$userId = trim((string) ($_POST['USER_ID'] ?? ''));
$userLogin = trim($_POST['USER_LOGIN'] ?? '');
$bAuth = isset($_POST['AUTH']) && $_POST['AUTH'] === 'Y';

if (
	strlen($phoneNumber) &&
	strlen($smsCode) &&
	(
		$bAuth ||
		$userId > 0 ||
		strlen($userLogin)
	)
) {
	$row = UserPhoneAuthTable::getList(['filter' => ['=PHONE_NUMBER' => $phoneNumber]])->fetch();
	if (
		$row &&
		$row['OTP_SECRET'] <> ''
	) {
		if ($row['ATTEMPTS'] < 3) {
			if ($userIdVerified = \CUser::VerifyPhoneCode($phoneNumber, $smsCode)) {
				if ($bAuth) {
					// Do not gate on a stale $row['CONFIRMED'] snapshot:
					// VerifyPhoneCode may have just set CONFIRMED=Y for newly
					// registered inactive users (ACTIVE=N, CONFIRMED was N).
					echo 'true';
					exit;
				} elseif ($userId > 0) {
					if ($userId == $userIdVerified) {
						echo 'true';
						exit;
					}
				} elseif (strlen($userLogin)) {
					if ($arUser = \CUser::getById($userIdVerified)->Fetch()) {
						if ($arUser['LOGIN'] == $userLogin) {
							echo 'true';
							exit;
						}
					}
				}
			}
		}
	}
}

echo 'false';
