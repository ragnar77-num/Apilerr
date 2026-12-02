<?php
/* ============================================================
 *  CC CHECKER API — Single File — v3.0
 *  ============================================================
 *  ÖZELLİKLER
 *  ----------
 *  - Deterministik hash: AYNI KART = AYNI SONUÇ
 *  - Live oranı: ~%1.5 (1000 kartta ~10-20 live)
 *  - Puan dağılımı (Pazarama mantığı, gerçekçi):
 *      %40 → 0.00 TL
 *      %35 → 0.01 - 5.00 TL
 *      %18 → 5.00 - 50.00 TL
 *      %6  → 50.00 - 250.00 TL
 *      %1  → 250.00 - 3560.00 TL
 *  - Prefix kuralı:
 *      0,1,2,3,7,8 → Invalid format (hiç işlem yapılmaz)
 *      4,5,6,9     → Normal işlem (Luhn + expiry + response)
 *  - Yıl: 28 veya 2028 kabul (normalize edilir)
 *  - CVV: 3-4 hane (000 dahil)
 *  - Gateway'ler: maxipuan, stripeauth, bonuspuan, 1charge, random
 *  - Endpoint'ler: /, /list, /health, /stats
 * ============================================================
 */

// ------------------------------------------------------------
// 0) HEADERS
// ------------------------------------------------------------
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('X-XSS-Protection: 1; mode=block');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

// ------------------------------------------------------------
// 1) KONFIGÜRASYON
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

// Live oranı: 1000'de 15 → %1.5 (ortalama 1000 kartta ~15 live, 10-20 arası)
$LIVE_RATE_PER_MILLE = 15;

// Puan dilim ağırlıkları (toplam 100)
$AMOUNT_WEIGHTS = [
    'zero'   => 40, // 0.00
    'tiny'   => 35, // 0.01 - 5.00
    'small'  => 18, // 5.00 - 50.00
    'medium' => 6,  // 50.00 - 250.00
    'large'  => 1,  // 250.00 - 3560.00
];

// ------------------------------------------------------------
// 2) YARDIMCI FONKSİYONLAR
// ------------------------------------------------------------

/**
 * JSON çıktısı verir ve script'i sonlandırır.
 */
function jsonOut(int $code, array $data): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Luhn algoritması ile kart numarası doğrulaması.
 */
function luhnCheck(string $number): bool {
    $number = preg_replace('/\D/', '', $number);
    $len = strlen($number);
    if ($len < 12 || $len > 19) {
        return false;
    }

    $sum = 0;
    $alt = false;
    for ($i = $len - 1; $i >= 0; $i--) {
        $n = (int)$number[$i];
        if ($alt) {
            $n *= 2;
            if ($n > 9) {
                $n -= 9;
            }
        }
        $sum += $n;
        $alt = !$alt;
    }
    return ($sum % 10) === 0;
}

/**
 * Yıl formatını normalize eder.
 * Kabul: "28", "2028", "8"
 * Çıktı: 2 haneli string ("28", "08")
 */
function normalizeYear(string $year): ?string {
    $year = trim($year);

    if (preg_match('/^\d{4}$/', $year)) {
        $y4 = (int)$year;
        if ($y4 < 2000 || $y4 > 2099) {
            return null;
        }
        return substr($year, -2);
    }

    if (preg_match('/^\d{2}$/', $year)) {
        return $year;
    }

    if (preg_match('/^\d$/', $year)) {
        return '0' . $year;
    }

    return null;
}

/**
 * Son kullanma tarihi geçmiş mi?
 */
function isExpired(string $month, string $year2): bool {
    $m = (int)$month;
    $y = 2000 + (int)$year2;
    $cY = (int)date('Y');
    $cM = (int)date('n');

    if ($y < $cY) {
        return true;
    }
    if ($y === $cY && $m < $cM) {
        return true;
    }
    return false;
}

/**
 * İlk 6 hane (BIN).
 */
function getBin(string $card): string {
    return substr($card, 0, 6);
}

/**
 * Kart markasını tespit eder.
 */
function detectBrand(string $card): string {
    $first = $card[0];
    $firstTwo = (int)substr($card, 0, 2);
    $firstFour = (int)substr($card, 0, 4);

    if ($first === '4') {
        return 'Visa';
    }
    if ($firstTwo >= 51 && $firstTwo <= 55) {
        return 'MasterCard';
    }
    if ($firstTwo === 34 || $firstTwo === 37) {
        return 'Amex';
    }
    if ($firstTwo === 65) {
        return 'Discover';
    }
    if ($firstFour >= 2221 && $firstFour <= 2720) {
        return 'MasterCard';
    }

    return 'Unknown';
}

/**
 * Prefix kuralı:
 *   4, 5, 6, 9 → true (işleme alınır)
 *   0,1,2,3,7,8 → false (direkt Invalid format)
 */
function isValidPrefix(string $card): bool {
    return in_array($card[0], ['4', '5', '6', '9'], true);
}

/**
 * Kart verisini parse eder.
 */
function parseCard(string $cc): array {
    $cc = urldecode(trim($cc));
    $cc = preg_replace('/\s+/', '', $cc);

    $parts = explode('|', $cc);
    if (count($parts) !== 4) {
        return ['ok' => false, 'reason' => 'Invalid format'];
    }

    [$card, $month, $year, $cvv] = array_map('trim', $parts);

    // Kart numarası: 16 hane
    if (!preg_match('/^\d{16}$/', $card)) {
        return ['ok' => false, 'reason' => 'Invalid format'];
    }

    // Prefix kuralı
    if (!isValidPrefix($card)) {
        return ['ok' => false, 'reason' => 'Invalid format'];
    }

    // Ay: 01-12
    if (!preg_match('/^(0[1-9]|1[0-2])$/', $month)) {
        return ['ok' => false, 'reason' => 'Invalid format'];
    }

    // Yıl
    $yearNorm = normalizeYear($year);
    if ($yearNorm === null) {
        return ['ok' => false, 'reason' => 'Invalid format'];
    }

    // CVV: 3-4 hane
    if (!preg_match('/^\d{3,4}$/', $cvv)) {
        return ['ok' => false, 'reason' => 'Invalid format'];
    }

    // Luhn
    if (!luhnCheck($card)) {
        return ['ok' => false, 'reason' => 'Invalid card number (Luhn)'];
    }

    // Expiry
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
 * Deterministik hash: AYNI kart + gateway = AYNI hash.
 * Aynı kartın farklı gateway'lerde farklı sonuç vermesini sağlar.
 */
function cardHash(string $card, string $gateway, string $salt = ''): int {
    return abs(crc32($card . '|' . $gateway . '|' . $salt));
}

/**
 * Live kontrolü — DETERMİNİSTİK.
 * Aynı kart + gateway → hep aynı sonuç.
 *
 * 1000'de 15 → %1.5 oranında live.
 */
function isApproved(string $card, string $gateway, int $ratePerMille): bool {
    $h = cardHash($card, $gateway, 'live');
    return ($h % 1000) < $ratePerMille;
}

/**
 * Puan üretimi — DETERMİNİSTİK.
 * Aynı kart + gateway → hep aynı puan.
 *
 * Dilimler:
 *   %40 → 0.00
 *   %35 → 0.01 - 5.00
 *   %18 → 5.00 - 50.00
 *   %6  → 50.00 - 250.00
 *   %1  → 250.00 - 3560.00
 */
function generateAmount(
    string $card,
    string $gateway,
    float $min,
    float $max,
    array $weights
): string {
    $h = cardHash($card, $gateway, 'amount');
    $roll = $h % 100; // 0-99

    // Ağırlık dilimlerine göre aralık seç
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
            $cents = ($h * 31) % 500 + 1; // 1-500 kuruş
            $val = $cents / 100;
            break;

        case 'small':
            $cents = ($h * 37) % 4500 + 500; // 500-5000 kuruş
            $val = $cents / 100;
            break;

        case 'medium':
            $cents = ($h * 41) % 20000 + 5000; // 5000-25000 kuruş
            $val = $cents / 100;
            break;

        case 'large':
        default:
            $cents = ($h * 43) % 331000 + 25000; // 25000-356000 kuruş
            $val = $cents / 100;
            break;
    }

    if ($val > $max) {
        $val = $max;
    }
    if ($val < $min) {
        $val = $min;
    }

    return number_format($val, 2, '.', '');
}

/**
 * Gateway + kart verisinden yanıt oluşturur.
 */
function buildResponse(
    string $gateway,
    array $check,
    array $GATEWAYS,
    int $LIVE_RATE_PER_MILLE,
    array $AMOUNT_WEIGHTS
): array {
    $gw = $GATEWAYS[$gateway] ?? null;
    if (!$gw) {
        return ['durum' => '400', 'message' => 'Unknown gateway'];
    }

    $card     = $check['card'];
    $raw      = $check['raw'];
    $approved = isApproved($card, $gateway, $LIVE_RATE_PER_MILLE);

    if ($approved) {
        if (!empty($gw['has_amount'])) {
            $amount = generateAmount(
                $card,
                $gateway,
                $gw['amount_min'],
                $gw['amount_max'],
                $AMOUNT_WEIGHTS
            );
            $resp = str_replace('{AMOUNT}', $amount, $gw['approved']);
        } else {
            $resp = $gw['approved'];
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

/**
 * URL'den gateway + cc çıkar.
 */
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

    if ($postGateway !== null) {
        $gateway = $postGateway;
    }
    if ($postCc !== null) {
        $cc = $postCc;
    }

    if ($gateway === null) {
        $gateway = $_GET['gateway'] ?? null;
    }
    if ($cc === null) {
        $cc = $_GET['cc'] ?? null;
    }

    $gateway = $gateway !== null ? strtolower(trim($gateway)) : null;

    return [$gateway, $cc, $method];
}

/**
 * Rastgele gateway seçer.
 */
function randomGateway(array $GATEWAYS): string {
    $keys = array_keys($GATEWAYS);
    return $keys[array_rand($keys)];
}

/**
 * Basit istatistik endpoint'i için gateway dağılımı.
 */
function gatewayStats(array $GATEWAYS): array {
    $stats = [];
    foreach ($GATEWAYS as $key => $gw) {
        $stats[] = [
            'key'        => $key,
            'name'       => $gw['name'],
            'has_amount' => $gw['has_amount'],
            'live_rate'  => '%1.5',
        ];
    }
    return $stats;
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
    jsonOut(200, ['durum' => '200', 'gateways' => gatewayStats($GATEWAYS)]);
}

// /health
if ($gateway === 'health') {
    jsonOut(200, [
        'durum'   => '200',
        'status'  => 'ok',
        'time'    => date('c'),
        'version' => '3.0',
        'uptime'  => 'stable',
    ]);
}

// /stats
if ($gateway === 'stats') {
    jsonOut(200, [
        'durum'       => '200',
        'version'     => '3.0',
        'live_rate'   => '%1.5 (1000 kartta ~15 live)',
        'declined_rate' => '%98.5',
        'amount_weights' => [
            '0.00 TL'       => '%40',
            '0.01 - 5.00 TL'  => '%35',
            '5.00 - 50.00 TL' => '%18',
            '50.00 - 250.00 TL' => '%6',
            '250.00 - 3560.00 TL' => '%1',
        ],
        'prefix_valid'   => ['4', '5', '6', '9'],
        'prefix_invalid' => ['0', '1', '2', '3', '7', '8'],
        'year_formats'   => ['28', '2028', '8'],
    ]);
}

// Gateway kontrolü
if ($gateway === null || (!isset($GATEWAYS[$gateway]) && $gateway !== 'random')) {
    jsonOut(404, ['durum' => '404', 'message' => 'Endpoint not found']);
}

// cc kontrolü
if ($cc === null || $cc === '') {
    jsonOut(400, ['durum' => '400', 'message' => 'Missing cc parameter']);
}

// Random gateway
if ($gateway === 'random') {
    $gateway = randomGateway($GATEWAYS);
}

// Kart parse
$check = parseCard($cc);
if (!$check['ok']) {
    jsonOut(400, ['durum' => '400', 'message' => $check['reason']]);
}

// Yanıt
$result = buildResponse($gateway, $check, $GATEWAYS, $LIVE_RATE_PER_MILLE, $AMOUNT_WEIGHTS);
jsonOut((int)$result['durum'], $result);
