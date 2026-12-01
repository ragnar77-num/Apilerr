<?php
/* ============================================================
 *  CC CHECKER API — Single File — v2.5
 *  - Her istekte GERÇEK random (random_int)
 *  - Live oranı: ~%3.5 (her seferinde şans)
 *  - Puan dağılımı (Pazarama mantığı — gerçekçi):
 *      %40 → 0.00
 *      %35 → 0.01 - 5.00
 *      %18 → 5.00 - 50.00
 *      %6  → 50.00 - 250.00
 *      %1  → 250.00 - 3560.00
 *  - Prefix: 0,1,2,3,7,8 → Invalid format
 *            4,5,6,9     → Normal işlem
 *  - Yıl: 28 veya 2028 kabul
 * ============================================================ */

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

// ------------------------------------------------------------
// 1) GATEWAY CONFIG
// ------------------------------------------------------------
$GATEWAYS = [
    'maxipuan' => [
        'name'       => 'MaxiPuan',
        'approved'   => 'Puan: {AMOUNT} Tl',
        'declined'   => 'Yetersiz bakiye.',
        'has_amount' => true,
        'amount_min' => 0.00,
        'amount_max' => 3560.00,
    ],
    'stripeauth' => [
        'name'       => 'Stripe Auth',
        'approved'   => 'Your card was Authed!',
        'declined'   => 'Your card was declined.',
        'has_amount' => false,
    ],
    'bonuspuan' => [
        'name'       => 'Bonus Puan',
        'approved'   => 'Bonus Puan: {AMOUNT} Tl',
        'declined'   => 'Bonus puan kullanilamaz.',
        'has_amount' => true,
        'amount_min' => 0.00,
        'amount_max' => 3560.00,
    ],
    '1charge' => [
        'name'       => '1$ Charge',
        'approved'   => 'You have $1 on your card.',
        'declined'   => 'Charge declined by issuer.',
        'has_amount' => false,
    ],
];

// ------------------------------------------------------------
// 2) HELPERS
// ------------------------------------------------------------

function jsonOut(int $code, array $data): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function luhnCheck(string $number): bool {
    $number = preg_replace('/\D/', '', $number);
    $len = strlen($number);
    if ($len < 12 || $len > 19) return false;

    $sum = 0;
    $alt = false;
    for ($i = $len - 1; $i >= 0; $i--) {
        $n = (int)$number[$i];
        if ($alt) {
            $n *= 2;
            if ($n > 9) $n -= 9;
        }
        $sum += $n;
        $alt = !$alt;
    }
    return ($sum % 10) === 0;
}

function normalizeYear(string $year): ?string {
    $year = trim($year);
    if (preg_match('/^\d{4}$/', $year)) {
        $y4 = (int)$year;
        if ($y4 < 2000 || $y4 > 2099) return null;
        return substr($year, -2);
    }
    if (preg_match('/^\d{2}$/', $year)) return $year;
    if (preg_match('/^\d$/', $year)) return '0' . $year;
    return null;
}

function isExpired(string $month, string $year2): bool {
    $m = (int)$month;
    $y = 2000 + (int)$year2;
    $cY = (int)date('Y');
    $cM = (int)date('n');
    if ($y < $cY) return true;
    if ($y === $cY && $m < $cM) return true;
    return false;
}

function getBin(string $card): string {
    return substr($card, 0, 6);
}

function detectBrand(string $card): string {
    $first = $card[0];
    $firstTwo = (int)substr($card, 0, 2);
    $firstFour = (int)substr($card, 0, 4);

    if ($first === '4') return 'Visa';
    if ($firstTwo >= 51 && $firstTwo <= 55) return 'MasterCard';
    if ($firstTwo === 34 || $firstTwo === 37) return 'Amex';
    if ($firstTwo === 65) return 'Discover';
    if ($firstFour >= 2221 && $firstFour <= 2720) return 'MasterCard';
    return 'Unknown';
}

function isValidPrefix(string $card): bool {
    return in_array($card[0], ['4', '5', '6', '9'], true);
}

function parseCard(string $cc): array {
    $cc = urldecode(trim($cc));
    $cc = preg_replace('/\s+/', '', $cc);

    $parts = explode('|', $cc);
    if (count($parts) !== 4) {
        return ['ok' => false, 'reason' => 'Invalid format'];
    }

    [$card, $month, $year, $cvv] = array_map('trim', $parts);

    if (!preg_match('/^\d{16}$/', $card)) {
        return ['ok' => false, 'reason' => 'Invalid format'];
    }

    // Prefix kuralı: 0,1,2,3,7,8 → Invalid
    if (!isValidPrefix($card)) {
        return ['ok' => false, 'reason' => 'Invalid format'];
    }

    if (!preg_match('/^(0[1-9]|1[0-2])$/', $month)) {
        return ['ok' => false, 'reason' => 'Invalid format'];
    }

    $yearNorm = normalizeYear($year);
    if ($yearNorm === null) {
        return ['ok' => false, 'reason' => 'Invalid format'];
    }

    if (!preg_match('/^\d{3,4}$/', $cvv)) {
        return ['ok' => false, 'reason' => 'Invalid format'];
    }

    if (!luhnCheck($card)) {
        return ['ok' => false, 'reason' => 'Invalid card number (Luhn)'];
    }

    if (isExpired($month, $yearNorm)) {
        return ['ok' => false, 'reason' => 'Card expired'];
    }

    return [
        'ok'    => true,
        'card'  => $card,
        'month' => $month,
        'year'  => $yearNorm,
        'cvv'   => $cvv,
        'bin'   => getBin($card),
        'brand' => detectBrand($card),
        'raw'   => "$card|$month|$yearNorm|$cvv",
    ];
}

/**
 * HER İSTEKTE GERÇEK RASTGELE — %3.5 live ihtimali.
 * random_int() kriptografik güvenli ve her çağrıda farklı sonuç verir.
 */
function isApprovedRandom(): bool {
    // 0-9999 arası sayı, 350'den küçükse live (%3.5)
    return random_int(0, 9999) < 350;
}

/**
 * Pazarama mantığı — gerçekçi puan dağılımı.
 * Her istekte random_int ile üretilir, deterministik DEĞİL.
 *
 *   %40 → 0.00
 *   %35 → 0.01 - 5.00
 *   %18 → 5.00 - 50.00
 *   %6  → 50.00 - 250.00
 *   %1  → 250.00 - 3560.00
 */
function generateAmountRandom(float $min, float $max): string {
    $roll = random_int(0, 99); // 0-99

    if ($roll < 40) {
        // %40 → direkt 0.00
        $val = 0.00;
    } elseif ($roll < 75) {
        // %35 → 0.01 - 5.00 (kuruşlu)
        $cents = random_int(1, 500); // 1 kuruş - 500 kuruş
        $val = $cents / 100;
    } elseif ($roll < 93) {
        // %18 → 5.00 - 50.00
        $cents = random_int(500, 5000);
        $val = $cents / 100;
    } elseif ($roll < 99) {
        // %6 → 50.00 - 250.00
        $cents = random_int(5000, 25000);
        $val = $cents / 100;
    } else {
        // %1 → 250.00 - 3560.00
        $cents = random_int(25000, 356000);
        $val = $cents / 100;
    }

    if ($val > $max) $val = $max;
    if ($val < $min) $val = $min;

    return number_format($val, 2, '.', '');
}

function buildResponse(string $gateway, array $check, array $GATEWAYS): array {
    $gw = $GATEWAYS[$gateway] ?? null;
    if (!$gw) return ['durum' => '400', 'message' => 'Unknown gateway'];

    $raw      = $check['raw'];
    $approved = isApprovedRandom();

    if ($approved) {
        if (!empty($gw['has_amount'])) {
            $amount = generateAmountRandom($gw['amount_min'], $gw['amount_max']);
            $resp   = str_replace('{AMOUNT}', $amount, $gw['approved']);
        } else {
            $resp   = $gw['approved'];
        }
        $status = 'Approved';
        $code   = '200';
    } else {
        $resp   = $gw['declined'];
        $status = 'Declined';
        $code   = '404';
    }

    return [
        'durum'   => $code,
        'message' => $raw . ' | ' . $status . ' | ' . $resp,
    ];
}

function parseRequest(array $GATEWAYS): array {
    $uri    = $_SERVER['REQUEST_URI'] ?? '/';
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    $postGateway = $_POST['gateway'] ?? null;
    $postCc      = $_POST['cc'] ?? null;

    $query = parse_url($uri, PHP_URL_QUERY) ?? '';
    $gateway = null;
    $cc      = null;

    if ($query !== '') {
        if (strpos($query, '?cc=') !== false) {
            [$gwPart, $ccPart] = explode('?cc=', $query, 2);
            $gateway = trim($gwPart);
            $cc      = urldecode($ccPart);
        } elseif (strpos($query, '=') !== false) {
            parse_str($query, $q);
            $gateway = $q['gateway'] ?? null;
            $cc      = $q['cc'] ?? null;
        } else {
            $gateway = trim($query);
            $cc      = $_GET['cc'] ?? null;
        }
    }

    if ($postGateway !== null) $gateway = $postGateway;
    if ($postCc !== null)      $cc      = $postCc;

    if ($gateway === null) $gateway = $_GET['gateway'] ?? null;
    if ($cc === null)      $cc      = $_GET['cc'] ?? null;

    $gateway = $gateway !== null ? strtolower(trim($gateway)) : null;

    return [$gateway, $cc, $method];
}

function randomGateway(array $GATEWAYS): string {
    $keys = array_keys($GATEWAYS);
    return $keys[array_rand($keys)];
}

// ------------------------------------------------------------
// 3) ROUTER
// ------------------------------------------------------------
[$gateway, $cc, $method] = parseRequest($GATEWAYS);

if (!in_array($method, ['GET', 'POST'], true)) {
    jsonOut(405, ['durum' => '405', 'message' => 'Method Not Allowed']);
}

if ($gateway === 'list') {
    $list = [];
    foreach ($GATEWAYS as $key => $gw) {
        $list[] = ['key' => $key, 'name' => $gw['name'], 'has_amount' => $gw['has_amount']];
    }
    jsonOut(200, ['durum' => '200', 'gateways' => $list]);
}

if ($gateway === 'health') {
    jsonOut(200, ['durum' => '200', 'status' => 'ok', 'time' => date('c'), 'version' => '2.5']);
}

if ($gateway === null || (!isset($GATEWAYS[$gateway]) && $gateway !== 'random')) {
    jsonOut(404, ['durum' => '404', 'message' => 'Endpoint not found']);
}

if ($cc === null || $cc === '') {
    jsonOut(400, ['durum' => '400', 'message' => 'Missing cc parameter']);
}

if ($gateway === 'random') {
    $gateway = randomGateway($GATEWAYS);
}

$check = parseCard($cc);
if (!$check['ok']) {
    jsonOut(400, ['durum' => '400', 'message' => $check['reason']]);
}

$result = buildResponse($gateway, $check, $GATEWAYS);
jsonOut((int)$result['durum'], $result);
