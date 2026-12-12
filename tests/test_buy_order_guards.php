<?php
declare(strict_types=1);

/**
 * Pure checks behind api/buy-order.php: payment-to-sender binding and the
 * honeypot/slider bot checks. No DB, no network.
 *
 * Run:  php tests/test_buy_order_guards.php
 */

require_once __DIR__ . '/../src/Config.php';
require_once __DIR__ . '/../src/Cardano/Address.php';
require_once __DIR__ . '/../src/Api/HumanCheck.php';

use RareFolio\Api\HumanCheck;
use RareFolio\Cardano\Address;

$pass = 0; $fail = 0;
function t(string $name, callable $fn): void {
    global $pass, $fail;
    echo "- $name ... ";
    try { $fn(); $pass++; echo "ok\n"; }
    catch (Throwable $e) { $fail++; echo "FAIL: " . $e->getMessage() . "\n"; }
}
function check(bool $cond, string $msg): void { if (!$cond) throw new RuntimeException($msg); }

// CIP-19 test vector: type-0 base address (payment key hash + stake key hash).
$bech = 'addr1qx2fxv2umyhttkxyxp8x0dlpdt3k6cwng5pxj3jhsydzer3n0d3vllmyqwsx5wktcd8cc3sq835lu7drv2xwl2wywfgse35a3x';
$pay   = '9493315cd92eb5d8c4304e67b7e16ae36d61d34502694657811a2c8e';
$stake = '337b62cfff6403a06a3acbc34f8c46003c69fe79a3628cefa9c47251';
$hex   = '01' . $pay . $stake;
$otherPay   = str_repeat('ab', 28);
$otherStake = str_repeat('cd', 28);

t('bech32 decodes to CIP-19 bytes', fn() => check(bin2hex((string) Address::bytes($bech)) === $hex, 'bytes mismatch'));
t('bad bech32 checksum is rejected', fn() => check(Address::bytes(substr($bech, 0, -1) . 'q') === null, 'accepted bad checksum'));
t('hex (CIP-30) and bech32 forms share a payment key', fn() => check(Address::samePaymentKey($hex, $bech), 'no match'));
t('enterprise address with same payment key matches', fn() => check(Address::samePaymentKey('61' . $pay, $bech), 'no match'));
t('same stake key, other payment key is not the same payment key', fn() => check(!Address::samePaymentKey('01' . $otherPay . $stake, $bech), 'matched'));
t('same stake key is detected as a stake match', fn() => check(Address::sameStakeKey('01' . $otherPay . $stake, $bech), 'no match'));
t('unrelated wallet does not match', fn() => check(!Address::samePaymentKey('01' . $otherPay . $otherStake, $bech) && !Address::sameStakeKey('01' . $otherPay . $otherStake, $bech), 'matched'));
t('enterprise vs base with other payment key does not match', fn() => check(!Address::samePaymentKey('61' . $otherPay, $bech), 'matched'));

t('delivery: payment-key match delivers to the buyer address', fn() => check(Address::deliveryAddress(
    ['inputs' => [['address' => $bech, 'amount' => []]]], $hex) === $hex, 'wrong address'));
t('delivery: mixed address (attacker payment key + victim stake key) never gets the NFT', function () use ($bech, $otherPay, $stake) {
    $mixed = '01' . $otherPay . $stake;
    $to = Address::deliveryAddress(['inputs' => [['address' => $bech]]], $mixed);
    check($to !== $mixed, 'delivered to the client-supplied mixed address');
    check($to === $bech, 'stake-only match must deliver to the spent input address');
});
t('delivery: someone else\'s tx is refused (front-run)', fn() => check(Address::deliveryAddress(
    ['inputs' => [['address' => $bech]]], '01' . $otherPay . $otherStake) === null, 'accepted'));
t('delivery: collateral/reference inputs do not count', fn() => check(Address::deliveryAddress(
    ['inputs' => [['address' => $bech, 'collateral' => true], ['address' => $bech, 'reference' => true]]], $hex) === null, 'accepted'));
t('delivery: no inputs is refused', fn() => check(Address::deliveryAddress([], $hex) === null, 'accepted'));

$ok = ['qap_check' => '', 'human_target_value' => 76, 'human_slider_value' => 100, 'human_elapsed_ms' => 2000];
t('human check passes a real submission', fn() => check(HumanCheck::failure($ok) === null, 'refused'));
t('honeypot filled is refused', fn() => check(HumanCheck::failure(['qap_check' => 'x'] + $ok) !== null, 'accepted'));
t('missing fields are refused', fn() => check(HumanCheck::failure([]) !== null, 'accepted'));
t('target outside 60..92 is refused', fn() => check(HumanCheck::failure(['human_target_value' => 50] + $ok) !== null, 'accepted'));
t('slider below target is refused', fn() => check(HumanCheck::failure(['human_slider_value' => 70] + $ok) !== null, 'accepted'));
t('instant post is refused', fn() => check(HumanCheck::failure(['human_elapsed_ms' => 300] + $ok) !== null, 'accepted'));
t('hCaptcha unconfigured checks nothing', fn() => check(!HumanCheck::hcaptchaEnabled() && HumanCheck::hcaptchaOk(''), 'blocked'));

echo "\nResults: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
