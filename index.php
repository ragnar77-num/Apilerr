<?php
/* ============================================================
 *  CC CHECKER API — Single File — v4.2
 *  ============================================================
 *  Her gateway için SABİT response (tek mesaj):
 *    maxipuan    → Approved: "Puan: {AMOUNT} Tl" | Declined: "Yetersiz bakiye."
 *    bonuspuan   → Approved: "Bonus Puan: {AMOUNT} Tl" | Declined: "Bonus puan kullanilamaz."
 *    stripeauth  → Approved: "Card authorized successfully." | Declined: "Do not honor."
 *    1charge     → Approved: "Payment captured successfully." | Declined: "Transaction not permitted."
 *
 *  Live oranları:
 *    maxipuan    → %2.0
 *    bonuspuan   → %1.8
 *    stripeauth  → %1.2
 *    1charge     → %0.8
 *
 *  CVV 000 → auth + charge için CVV Error
 *  Deterministik: Aynı kart + gateway = AYNI sonuç
 *  Prefix: 0,1,2,3,7,8 → Invalid format
 *          4,5,6,9     → Normal işlem
 *  Yıl: 28 / 2028 kabul
 * ============================================================
 */

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('X-XSS-Protection: 1; mode=block');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

// ------------------------------------------------------------
// 1) GATEWAY KONFİGÜRASYONU (SABİT RESPONSE)
// ------------------------------------------------------------
$GATEWAYS = [
    'maxipuan' => [
        'name'          => 'MaxiPuan',
        'type'          => 'puan',
        'live_rate'     => 20,   // %2.0
        'has_amount'    => true,
        'amount_min'    => 0.00,
        'amount_max'    => 3560.00,
        'cvv_000_ok'    => true,
        'puan_label'    => 'Puan',
        'approved_resp' => '{LABEL}: {AMOUNT} Tl',
        'declined_resp' => 'Yetersiz bakiye.',
    ],

    'bonuspuan' => [
        'name'          => 'Bonus Puan',
        'type'          => 'puan',
        'live_rate'     => 18,   // %1.8
        'has_amount'    => true,
        'amount_min'    => 0.00,
        'amount_max'    => 3560.00,
        'cvv_000_ok'    => true,
        'puan_label'    => 'Bonus Puan',
        'approved_resp' => '{LABEL}: {AMOUNT} Tl',
        'declined_resp' => 'Bonus puan kullanilamaz.',
    ],

    'stripeauth' => [
        'name'          => 'Stripe Auth',
        'type'          => 'auth',
        'live_rate'     => 12,   // %1.2
        'has_amount'    => false,
        'cvv_000_ok'    => false,
        'approved_resp' => 'Card authorized successfully.',
        'declined_resp' => 'Do not honor.',
    ],

    '1charge' => [
        'name'          => '1$ Charge',
        'type'          => 'charge',
        'live_rate'     => 8,    // %0.8
        'has_amount'    => false,
        'cvv_000_ok'    => false,
        'approved_resp' => 'Payment captured successfully.',
        'declined_resp' => 'Transaction not permitted.',
    ],
];

// Puan dilim ağırlıkları
$AMOUNT_WEIGHTS = [
    'zero'   => 45, // %45 → 0.00
    'tiny'   => 32, // %32 → 0.01 - 5.00
    'small'  => 16, // %16 → 5.00 - 50.00
    'medium' => 5,  // %5  → 50.00 - 250.00
    'large'  => 2,  // %2  → 250.00 - 3560.00
];

// CVV Error mesajı (auth + charge için)
define('CVV_ERROR_MSG', 'CVV Error');

// ------------------------------------------------------------
// 2) YARDIMCI FONKSİYONLAR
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

function cardHash(string $card, string $gateway, string $salt = ''): int {
    return abs(crc32($card . '|' . $gateway . '|' . $salt));
}

function isApproved(string $card, string $gateway, int $liveRate): bool {
    $h = cardHash($card, $gateway, 'live');
    return ($h % 1000) < $liveRate;
}

function isCvvError(string $cvv, array $gw): bool {
    if ($gw['cvv_000_ok']) return false;
    return $cvv === '000';
}

function generateAmount(
    string $card,
    string $gateway,
    float $min,
    float $max,
    array $weights
): string {
    $h = cardHash($card, $gateway, 'amount');
    $roll = $h % 100;

    $cumulative = 0;
    $selected = 'zero';

    foreach ($weights as $key => $weight) {
        $cumulative += $weight;
        if ($roll < $cumulative) {
            $selected = $key;
            break;
        }
    }

    switch ($selected) {
        case 'zero':
            $val = 0.00;
            break;
        case 'tiny':
            $cents = ($h * 31) % 500 + 1;
            $val = $cents / 100;
            break;
        case 'small':
            $cents = ($h * 37) % 4500 + 500;
            $val = $cents / 100;
            break;
        case 'medium':
            $cents = ($h * 41) % 20000 + 5000;
            $val = $cents / 100;
            break;
        case 'large':
        default:
            $cents = ($h * 43) % 331000 + 25000;
            $val = $cents / 100;
            break;
    }

    if ($val > $max) $val = $max;
    if ($val < $min) $val = $min;

    return number_format($val, 2, '.', '');
}

/**
 * SABİT response üretir — her gateway için tek mesaj.
 */
function buildResponse(
    string $gateway,
    array $check,
    array $GATEWAYS,
    array $AMOUNT_WEIGHTS
): array {
    $gw = $GATEWAYS[$gateway] ?? null;
    if (!$gw) return ['durum' => '400', 'message' => 'Unknown gateway'];

    $card = $check['card'];
    $raw  = $check['raw'];
    $cvv  = $check['cvv'];

    // === CVV 000 KONTROLÜ ===
    if (isCvvError($cvv, $gw)) {
        return [
            'durum'   => '404',
            'message' => $raw . ' | Declined | ' . CVV_ERROR_MSG,
        ];
    }

    // === LIVE KONTROLÜ ===
    $approved = isApproved($card, $gateway, $gw['live_rate']);

    if ($approved) {
        if (!empty($gw['has_amount'])) {
            $amount = generateAmount(
                $card,
                $gateway,
                $gw['amount_min'],
                $gw['amount_max'],
                $AMOUNT_WEIGHTS
            );
            $label = $gw['puan_label'] ?? 'Puan';
            $resp = str_replace(
                ['{LABEL}', '{AMOUNT}'],
                [$label, $amount],
                $gw['approved_resp']
            );
        } else {
            $resp = $gw['approved_resp'];
        }

        return [
            'durum'   => '200',
            'message' => $raw . ' | Approved | ' . $resp,
        ];
    }

    // === DECLINED ===
    return [
        'durum'   => '404',
        'message' => $raw . ' | Declined | ' . $gw['declined_resp'],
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

// /list
if ($gateway === 'list') {
    $list = [];
    foreach ($GATEWAYS as $key => $gw) {
        $list[] = [
            'key'           => $key,
            'name'          => $gw['name'],
            'type'          => $gw['type'],
            'live_rate'     => '%' . ($gw['live_rate'] / 10),
            'has_amount'    => $gw['has_amount'],
            'cvv_000_ok'    => $gw['cvv_000_ok'],
            'approved_resp' => $gw['approved_resp'],
            'declined_resp' => $gw['declined_resp'],
        ];
    }
    jsonOut(200, ['durum' => '200', 'gateways' => $list]);
}

// /health
if ($gateway === 'health') {
    jsonOut(200, [
        'durum'   => '200',
        'status'  => 'ok',
        'time'    => date('c'),
        'version' => '4.2',
    ]);
}

// /stats
if ($gateway === 'stats') {
    jsonOut(200, [
        'durum'   => '200',
        'version' => '4.2',
        'gateways' => [
            'maxipuan'   => ['live_rate' => '%2.0', 'cvv_000' => 'OK', 'resp' => 'Puan: X Tl / Yetersiz bakiye.'],
            'bonuspuan'  => ['live_rate' => '%1.8', 'cvv_000' => 'OK', 'resp' => 'Bonus Puan: X Tl / Bonus puan kullanilamaz.'],
            'stripeauth' => ['live_rate' => '%1.2', 'cvv_000' => 'CVV Error', 'resp' => 'Card authorized successfully. / Do not honor.'],
            '1charge'    => ['live_rate' => '%0.8', 'cvv_000' => 'CVV Error', 'resp' => 'Payment captured successfully. / Transaction not permitted.'],
        ],
        'amount_weights' => [
            '0.00 TL'             => '%45',
            '0.01 - 5.00 TL'      => '%32',
            '5.00 - 50.00 TL'     => '%16',
            '50.00 - 250.00 TL'   => '%5',
            '250.00 - 3560.00 TL' => '%2',
        ],
        'prefix_valid'   => ['4', '5', '6', '9'],
        'prefix_invalid' => ['0', '1', '2', '3', '7', '8'],
        'year_formats'   => ['28', '2028', '8'],
    ]);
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

$result = buildResponse($gateway, $check, $GATEWAYS, $AMOUNT_WEIGHTS);
jsonOut((int)$result['durum'], $result);
