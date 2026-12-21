<?php
/**
 * ecran.php : Écran de salle : affichage TV plein écran, uniquement le direct.
 *
 * Pour chaque combat en cours : les combattants, le score officiel, la barre
 * « qui gagne », le chrono et les arbitres (sans le détail de leurs points).
 * La page se recharge seule quand un combat démarre, se termine ou change
 * (elle interroge ecran.php?etat=1). F ou double-clic : plein écran.
 */
require_once __DIR__ . '/config/config.php';

purgerCombatsExpires($pdo);

$nomApplication = getParametre($pdo, 'nom_application', 'Sabre Laser Arbitrage');
$retardActuel   = getParametreInt($pdo, 'retard_minutes', 0);
$pollMs         = getParametreInt($pdo, 'intervalle_actualisation_ms', 4000);

$enCours = $pdo->query(
    "SELECT c.*, j1.pseudo AS joueur1_pseudo, j2.pseudo AS joueur2_pseudo
     FROM combats c
     JOIN joueurs j1 ON j1.id = c.joueur1_id
     JOIN joueurs j2 ON j2.id = c.joueur2_id
     WHERE c.statut = 'en_cours'
     ORDER BY c.temps_debut ASC"
)->fetchAll();

// Prochain combat, annoncé quand il n'y a rien en direct
$prochain = $pdo->query(
    "SELECT c.*, j1.pseudo AS joueur1_pseudo, j2.pseudo AS joueur2_pseudo
     FROM combats c
     JOIN joueurs j1 ON j1.id = c.joueur1_id
     JOIN joueurs j2 ON j2.id = c.joueur2_id
     WHERE c.statut = 'a_venir' AND c.date_prevue IS NOT NULL
     ORDER BY c.date_prevue ASC, c.id ASC
     LIMIT 1"
)->fetch() ?: null;

$arbitresParCombat = [];
foreach ($enCours as $c) $arbitresParCombat[$c['id']] = getArbitresDuCombat($pdo, (int)$c['id']);

// Empreinte de ce qui est affiché (hors scores et chrono, suivis par live.js) :
// quand elle change, l'écran se recharge.
$infos = fn(array $c): array => [$c['id'], $c['joueur1_pseudo'], $c['joueur2_pseudo'], $c['date_prevue']];
$empreinte = md5(json_encode([
    array_map($infos, $enCours),
    array_map(fn($l) => array_map(fn($a) => [$a['role'], $a['username']], $l), $arbitresParCombat),
    $enCours || !$prochain ? null : $infos($prochain),
    $retardActuel, $nomApplication, attributsTheme($pdo, true), ASSETS_VERSION,
]));
if (isset($_GET['etat'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['etat' => $empreinte]);
    exit;
}

$rolesArbitres = ['central' => 'Central', 'coin1' => 'Coin 1', 'coin2' => 'Coin 2'];
?>
<!DOCTYPE html>
<html lang="fr" <?= attributsTheme($pdo, true) ?>>
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex">
<?= balisesIcones($pdo) ?>
<meta name="apple-mobile-web-app-capable" content="yes">
<script nonce="<?= e(cspNonce()) ?>" src="<?= e(asset('js/pwa.js')) ?>" defer></script>
<title>Écran de salle · <?= e($nomApplication) ?></title>
<link rel="stylesheet" href="<?= e(asset('css/style.css')) ?>">
<script nonce="<?= e(cspNonce()) ?>">
window.SABRE_CONFIG = {
    pollMs: <?= $pollMs ?>,
    serverNow: <?= (int)round(microtime(true) * 1000) ?>,
    tzOffsetMs: <?= (int)date('Z') * 1000 ?>,
    baseUrl: <?= json_encode(BASE_URL) ?>
};
window.SABRE_CONFIG.skew = window.SABRE_CONFIG.serverNow - Date.now();
window.serverNow = () => Date.now() + window.SABRE_CONFIG.skew;
window.BASE_URL = <?= json_encode(BASE_URL) ?>;
window.BLE_COMBATS_EN_COURS = <?= json_encode(array_map(fn($c) => ['id' => (int)$c['id'], 'j1' => $c['joueur1_pseudo'], 'j2' => $c['joueur2_pseudo']], $enCours)) ?>;
</script>
</head>
<body class="ec-page">
<?php require __DIR__ . '/includes/icons.php'; ?>

<header class="ec-top">
    <div class="ec-brand"><?= marqueHtml($pdo) ?><span class="ec-brand-nom"><?= e($nomApplication) ?></span></div>
    <div class="ec-top-end">
        <div class="ec-clock" data-server-clock aria-label="Heure du serveur"><?= date('H:i:s') ?></div>
        <button type="button" class="ec-fs" data-ec-fs title="Plein écran (F)" aria-label="Plein écran"><?= icon('maximize') ?></button>
    </div>
</header>

<main class="ec-body">
    <section class="ec-slide ec-slide-direct active" aria-label="En direct">
        <div class="ec-title">
            <?php if ($enCours): ?><span class="live-dot" aria-hidden="true"></span><?php endif; ?>
            En direct
            <?php if (count($enCours) > 1): ?><span class="ec-count"><?= count($enCours) ?> combats</span><?php endif; ?>
            <?php if ($retardActuel > 0): ?><span class="ec-retard"><?= icon('clock-alert') ?>Retard <?= $retardActuel ?> min</span><?php endif; ?>
        </div>
        <?php if (!$enCours): ?>
            <div class="ec-empty"><div>Aucun combat en cours
                <?php if ($prochain): ?><small>Prochain combat à <?= date('H:i', strtotime($prochain['date_prevue'])) ?> : <?= e($prochain['joueur1_pseudo']) ?> contre <?= e($prochain['joueur2_pseudo']) ?>, <span data-countdown-to="<?= dateVersMs($prochain['date_prevue']) ?>" data-late-text="imminent"></span></small><?php endif; ?>
            </div></div>
        <?php else: ?>
            <div class="ec-live" data-n="<?= count($enCours) ?>">
                <?php foreach ($enCours as $c): $etat = etatScore($pdo, $c); ?>
                    <article class="ec-fight" data-combat-id="<?= (int)$c['id'] ?>" data-statut="en_cours">
                        <div class="ec-duel">
                            <div class="ec-p1"><div class="side-label aka ec-side">Aka</div><div class="ec-name"><?= e($c['joueur1_pseudo']) ?></div><div class="ec-score js-score1"><?= fmtScore($etat['j1']) ?></div></div>
                            <div class="ec-vs" aria-hidden="true"></div>
                            <div class="ec-p2"><div class="side-label ao ec-side">Ao</div><div class="ec-name"><?= e($c['joueur2_pseudo']) ?></div><div class="ec-score js-score2"><?= fmtScore($etat['j2']) ?></div></div>
                        </div>
                        <?= barreAvantage($etat, $c['joueur1_pseudo'], $c['joueur2_pseudo'], 'lead-lg ec-lead', false, false) ?>
                        <div class="ec-timer timer js-timer" <?= attrsChrono($c) ?> role="timer" aria-label="Temps restant"><?= gmdate('i:s', tempsRestant($c)) ?></div>
                        <?php if ($arbitresParCombat[$c['id']]): ?>
                        <ul class="ec-arbitres" aria-label="Arbitres">
                            <?php foreach ($arbitresParCombat[$c['id']] as $a): ?>
                                <li><span class="role"><?= e($rolesArbitres[$a['role']] ?? $a['role']) ?></span><span class="nom"><?= e($a['username']) ?></span></li>
                            <?php endforeach; ?>
                        </ul>
                        <?php endif; ?>
                        <span class="visually-hidden js-live-status" aria-live="polite"></span>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

    </section>
</main>

<div id="ble-overlay" aria-live="assertive" aria-atomic="true">
    <div>
        <div class="ble-label" id="ble-overlay-label"></div>
        <div class="ble-who" id="ble-overlay-who"></div>
        <div class="ble-time" id="ble-overlay-time"></div>
    </div>
</div>

<a href="<?= BASE_URL ?>index.php" class="ec-quit">Quitter l'écran de salle</a>

<?= scriptJs('app.js') ?>
<?= scriptJs('live.js') ?>
<?= scriptJs('ble_ecran.js') ?>
<script nonce="<?= e(cspNonce()) ?>">
(function () {
    'use strict';
    // Un combat démarre, se termine ou change (noms, arbitres, retard, thème) : page rechargée.
    // Serveur injoignable : on garde l'affichage et on réessaie.
    const empreinte = <?= json_encode($empreinte) ?>;
    async function surveiller() {
        try {
            const r = await fetch(window.BASE_URL + 'ecran.php?etat=1', { cache: 'no-store' });
            const d = await r.json();
            if (d.etat && d.etat !== empreinte) { window.location.reload(); return; }
        } catch (_) { /* nouvelle tentative au prochain tour */ }
        setTimeout(surveiller, window.SABRE_CONFIG.pollMs);
    }
    setTimeout(surveiller, window.SABRE_CONFIG.pollMs);

    // Plein écran (bouton, touche F, double-clic)
    const fsBtn = document.querySelector('[data-ec-fs]');
    function pleinEcran() {
        if (document.fullscreenElement) document.exitFullscreen && document.exitFullscreen();
        else if (document.documentElement.requestFullscreen) document.documentElement.requestFullscreen().catch(() => {});
    }
    if (fsBtn) {
        if (!document.documentElement.requestFullscreen) fsBtn.hidden = true;
        fsBtn.addEventListener('click', pleinEcran);
    }
    document.addEventListener('dblclick', e => { if (!e.target.closest('button, a')) pleinEcran(); });
    document.addEventListener('fullscreenchange', () => document.body.classList.toggle('ec-fullscreen', !!document.fullscreenElement));

    document.addEventListener('keydown', e => {
        if (!e.ctrlKey && !e.metaKey && !e.altKey && (e.key === 'f' || e.key === 'F')) pleinEcran();
    });

    // Curseur et commandes masqués quand la souris ne bouge plus (TV)
    let inactif = null;
    const reveil = () => {
        document.body.classList.remove('ec-idle');
        clearTimeout(inactif);
        inactif = setTimeout(() => document.body.classList.add('ec-idle'), 3000);
    };
    ['mousemove', 'mousedown', 'keydown', 'touchstart'].forEach(ev => document.addEventListener(ev, reveil, { passive: true }));
    reveil();

    // L'écran ne doit pas se mettre en veille pendant le tournoi
    let verrou = null;
    async function garderAllume() {
        try {
            if (!('wakeLock' in navigator) || document.hidden) return;
            verrou = await navigator.wakeLock.request('screen');
            verrou.addEventListener('release', () => { verrou = null; });
        } catch (_) { /* refusé (ex. HTTP) : sans gravité */ }
    }
    document.addEventListener('visibilitychange', () => { if (!document.hidden && !verrou) garderAllume(); });
    garderAllume();
})();
</script>
</body>
</html>
