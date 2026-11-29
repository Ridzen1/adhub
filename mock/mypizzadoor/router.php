<?php
/**
 * Faux serveur MyPizzaDoor (Adial) pour tester cron/distributeurs/mypizzadoor_sync.php.
 * Routes et formats reproduits d'après le code du back-office (prod.mypizzadoor-pro.com),
 * relevé le 30/11/2026.
 *
 * Lancement : php -S 127.0.0.1:8098 mock/mypizzadoor/router.php
 * Config    : 'mypizzadoor_api' => 'http://127.0.0.1:8098/',
 *
 * Compte de test : pizzas@test.fr / test123 -> 2 distributeurs (+ 1 retiré)
 * Le mot de passe doit arriver haché comme le fait le site, sinon 401.
 */

const EMAIL = 'pizzas@test.fr';
const MDP   = 'test123';
const TOKEN = 'jeton-de-test';

$method = $_SERVER['REQUEST_METHOD'];
$path   = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
parse_str((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_QUERY), $q);
$body   = json_decode(file_get_contents('php://input') ?: 'null', true);
header('Content-Type: application/json; charset=utf-8');

function out(int $code, $data) { http_response_code($code); echo json_encode($data, JSON_UNESCAPED_UNICODE); exit; }

function hache(string $email, string $mdp): string
{
    $uid = 'ue' . preg_replace('/[^0-9a-zA-Z]/', '', base64_encode(hash('sha256', 'Adial-France User Salt' . $email, true)));
    return rawurlencode(base64_encode(hash('sha256', 'Salt for PWD' . $uid . $mdp, true)));
}

if ($method === 'POST' && $path === '/api/users/login') {
    if (($body['email'] ?? '') === EMAIL && ($body['password'] ?? '') === hache(EMAIL, MDP)) {
        out(200, ['token' => TOKEN, 'user' => ['id' => 'ue-test'], 'subscription' => 'gold']);
    }
    out(401, ['error' => 'bad credentials']);
}

if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer ' . TOKEN) {
    out(401, ['error' => 'unauthorized']);
}

$apds = [
    ['id' => 'apdA', 'name' => 'Romilly-sur-Seine', 'serialNumber' => '1496', 'group' => 'g1', 'retired' => false],
    ['id' => 'apdB', 'name' => 'Nogent sur Seine', 'serialNumber' => '742', 'group' => 'g1', 'retired' => false],
    ['id' => 'apdC', 'name' => 'Ancienne machine', 'serialNumber' => '100', 'group' => 'g1', 'retired' => true],
];

/** Jeu de données déterministe par jour : quelques ventes par machine */
function ventes_du_jour(string $jour): array
{
    $graine = (int) date('z', strtotime($jour));
    $ventes = [];
    foreach (['apdA' => 3, 'apdB' => 5] as $apd => $n) {
        for ($i = 0; $i < $n + $graine % 3; $i++) {
            $h = (11 + $i * 2) % 24;
            $ts = (new DateTimeImmutable("$jour " . sprintf('%02d:%02d:00', $h, 7 * $i % 60), new DateTimeZone('Europe/Paris')))->getTimestamp() * 1000;
            $deux = $i % 4 === 0;
            $ventes[] = ['id' => "$apd-$jour-$i", 'apdId' => $apd, 'date' => $ts,
                         'salePayments' => [['amount' => $deux ? '27.80' : '13.90', 'paymentType' => 'bankcard']],
                         'salePizzas' => $deux ? [['n' => 'KEBAB'], ['n' => 'CARNIVORE']] : [['n' => 'KEBAB']]];
        }
    }
    return $ventes;
}

switch (true) {
    case $method === 'GET' && $path === '/api/users/logout':
        out(200, ['ok' => true]);

    case $method === 'GET' && $path === '/api/apds/':
        out(200, ['apds' => $apds]);

    case $method === 'GET' && $path === '/api/groups/mines':
        out(200, ['groups' => [['id' => 'g1', 'name' => 'JACS DISTRIBUTION']]]);

    case $method === 'GET' && $path === '/api/groups/g1/daySales':
        $jour = (new DateTimeImmutable('@' . intdiv((int) $q['after'], 1000)))->setTimezone(new DateTimeZone('Europe/Paris'))->format('Y-m-d');
        out(200, ['daySales' => ventes_du_jour($jour)]);

    case $method === 'POST' && $path === '/proxy/sales/consolidated/':
        $jour = gmdate('Y-m-d', intdiv((int) $q['after'], 1000));
        $voulues = $body['apds'] ?? ['apdA', 'apdB'];
        $sales = [];
        foreach (ventes_du_jour($jour) as $v) {
            if (!in_array($v['apdId'], $voulues, true)) continue;
            $m = (float) $v['salePayments'][0]['amount'];
            $pizzas = [];
            foreach ($v['salePizzas'] as $k => $p) {
                $pizzas[] = ['pizzaHist' => ['pizzaId' => $p['n'], 'name' => $p['n']], 'pizzasCount' => 1,
                             'coldPizzasCount' => $k === 1 ? 1 : 0, 'theoricalPrice' => 13.90];
            }
            $sales[] = [
                'apdId' => $v['apdId'], 'date' => $jour . 'T00:00:00.000Z',
                'payments' => [['paymentType' => 'bankcard', 'amountWithTax' => (string) $m]],
                'taxes' => [['tvaRate' => 10, 'totalWithTax' => $m, 'taxAmount' => round($m / 11, 2)]],
                'reductions' => [],
                'pizzas' => $pizzas,
                'losses' => [],
            ];
        }
        // Une vente test (à ignorer) et une perte sur la machine B
        $sales[] = ['apdId' => 'apdB', 'date' => $jour . 'T00:00:00.000Z',
                    'payments' => [['paymentType' => 'test', 'amountWithTax' => '13.90']], 'taxes' => [], 'reductions' => [],
                    'pizzas' => [], 'losses' => [['pizzaHist' => ['pizzaId' => 'TARTIF', 'name' => "TARTIF'"],
                    'expiredCount' => 2, 'expiredAmount' => '27.80', 'unsoldCount' => 0, 'unsoldAmount' => '0']]];
        out(200, ['sales' => $sales]);
}

out(404, ['error' => "route inconnue : $method $path"]);
