<?php
require __DIR__ . '/_inc/inventory.php';
require __DIR__ . '/_inc/view.php';
require __DIR__ . '/_inc/usage.php';
require __DIR__ . '/_inc/charts.php';

// Cette page expose l'activité locale : elle ne répond qu'à cet ordinateur.
if (!is_local_request()) {
    http_response_code(403);
    exit("Accès refusé. Cette page ne répond qu'à cet ordinateur, sur localhost ou sur un nom d'hôte déclaré dans config.local.php (voir le README).");
}
set_time_limit(180);

$claude = home_dir() . '/.claude';
$history = usage_history($claude);
// Mémoire d'usage : à côté du dossier du dépôt, hors de la racine web.
$store = usage_store(dirname(__DIR__) . '/_data/usage.sqlite');
$files = usage_transcripts($claude, $store);
$all = usage_tokens($files, $claude . '/projects');
$state = read_json(home_dir() . '/.claude.json');
$today = date('Y-m-d');

// Période choisie dans la section Tokens : deux dates AAAA-MM-JJ, ignorées si elles ne sont pas valides.
$pickDay = static function (string $key): string {
    $value = $_GET[$key] ?? '';
    return is_string($value) && preg_match('/^(\d{4})-(\d\d)-(\d\d)\z/', $value, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $value : '';
};
$rangeFrom = $pickDay('du');
$rangeTo = $pickDay('au');
if ($rangeFrom !== '' && $rangeTo !== '' && $rangeFrom > $rangeTo) {
    [$rangeFrom, $rangeTo] = [$rangeTo, $rangeFrom];
}
$filtered = $rangeFrom !== '' || $rangeTo !== '';
$tokens = $filtered ? usage_tokens($files, $claude . '/projects', $rangeFrom, $rangeTo) : $all;
$period = match (true) {
    !$filtered => 'Sur toute la période',
    $rangeFrom === '' => "Jusqu'au " . date_fr($rangeTo),
    $rangeTo === '' => 'Depuis le ' . date_fr($rangeFrom),
    $rangeFrom === $rangeTo => 'Le ' . date_fr($rangeFrom),
    default => 'Du ' . date_fr($rangeFrom) . ' au ' . date_fr($rangeTo),
};
$presets = [
    '7 derniers jours' => date('Y-m-d', strtotime('-6 days')),
    '30 derniers jours' => date('Y-m-d', strtotime('-29 days')),
];

// Activité : messages par jour sur un an au plus.
$from = max($history['from'] ?: $today, date('Y-m-d', strtotime('-52 weeks')));
$activeDays = count(array_filter($history['days']));

// Heures de la journée.
$hours = [];
foreach ($history['hours'] as $hour => $count) {
    $hours[$hour . ' h'] = $count;
}
$hourTicks = [];
for ($hour = 0; $hour < 24; $hour += 3) {
    $hourTicks[$hour] = $hour . ' h';
}

// Projets : les plus sollicités depuis le début de l'historique.
$projects = [];
foreach (array_slice($history['projects'], 0, 15, true) as $path => $count) {
    $projects[short_path($path)] = $count;
}

// Tokens générés par jour, sur la période choisie ou, à défaut, sur les six dernières semaines.
$outputByDay = [];
$dayTicks = [];
$monthTicks = false;
if ($tokens['from'] !== '') {
    // Quelques transcriptions isolées peuvent être bien plus anciennes : sans période choisie, le graphique se limite à six semaines.
    $chartFrom = $filtered ? max($rangeFrom, $all['from']) : max($tokens['from'], date('Y-m-d', strtotime('-41 days')));
    $chartTo = $rangeTo !== '' ? min($rangeTo, $today) : $today;
    $series = fill_days(array_map(static fn($row) => $row[1], $tokens['days']), $chartFrom, $chartTo);
    // Au-delà de dix semaines, une date par lundi ne tient plus sous l'axe : on passe au premier du mois.
    $monthTicks = count($series) > 70;
    $i = 0;
    foreach ($series as $day => $value) {
        $outputByDay[date_fr($day)] = $value;
        if ($monthTicks ? date('j', strtotime($day)) === '1' : date('N', strtotime($day)) === '1') {
            $dayTicks[$i] = date('j/n', strtotime($day));
        }
        $i++;
    }
}

$tools = array_slice($tokens['tools'], 0, 15, true);
$skills = [];
foreach ($state['skillUsage'] ?? [] as $name => $usage) {
    $skills[$name] = (int) ($usage['usageCount'] ?? 0);
}
arsort($skills);
$skills = array_slice($skills, 0, 15, true);

$meta = array_filter(['Historique depuis le' => date_fr($history['from'])]);
$kpis = [
    ['Messages envoyés', nf($history['total']), '#activite'],
    ['Sessions', nf($history['sessions']), null],
    ["Jours d'activité", nf($activeDays), null],
    ['Tokens générés', short_number($all['total'][1]), '#tokens'],
    // Le montant en dollars va dans le libellé : les deux montants ne tiennent pas sur une ligne dans la tuile.
    ['Coût équivalent API (' . money_fr($all['total'][6]) . ')', money_fr($all['total'][6] / USD_PER_EUR, '€'), '#tokens'],
];
$sectionLinks = ['#activite' => 'Activité', '#projets' => 'Projets', '#tokens' => 'Tokens', '#outils' => 'Outils', '#skills' => 'Skills'];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title>Mon usage de Claude Code</title>
  <link rel="icon" href="data:,">
  <?php head_assets(); ?>
  <script src="assets/js/app.js?v=<?= filemtime(__DIR__ . '/assets/js/app.js') ?>" defer></script>
</head>
<body>
<?php page_header(
    'usage',
    'Mon usage de Claude Code',
    'Ce que vous avez demandé à Claude sur cet ordinateur, et ce que cela a consommé.',
    $meta, $kpis, $sectionLinks, false
); ?>

<main class="wrap">
  <section id="activite">
    <h2>Activité</h2>
    <p class="lede">Un carré par jour : plus sa couleur est intense, plus vous avez envoyé de messages à Claude ce jour-là. Survolez un carré pour voir le nombre.</p>
    <?php if ($history['total']): ?>
      <div class="scroll"><?= svg_heatmap($history['days'], $from, $today, 'messages') ?></div>
      <p class="ramp">Moins
        <svg width="77" height="13" aria-hidden="true"><?php for ($level = 0; $level < 5; $level++): ?><rect class="q<?= $level ?>" x="<?= $level * 16 ?>" width="13" height="13" rx="2"/><?php endfor; ?></svg>
        Plus
      </p>
      <h3 class="sub">Selon l'heure de la journée</h3>
      <p class="lede">Messages envoyés à chaque heure, tous jours confondus.</p>
      <div class="scroll"><?= svg_columns($hours, $hourTicks, 'nf', 'Messages par heure de la journée') ?></div>
    <?php else: ?>
      <p class="note">Aucun message dans <code>~/.claude/history.jsonl</code>.</p>
    <?php endif; ?>
  </section>

  <section id="projets">
    <h2>Projets</h2>
    <p class="lede">Les dossiers où vous avez le plus sollicité Claude depuis le début de l'historique.</p>
    <?= $projects ? bar_rows($projects, 'nf', 'Dossier', 'Messages') : '<p class="note">Aucun projet dans l\'historique.</p>' ?>
  </section>

  <section id="tokens">
    <h2>Tokens</h2>
    <?php if ($all['from'] !== ''): ?>
    <p class="lede">Claude Code efface les transcriptions anciennes ; cette page garde en mémoire les chiffres de celles qu'elle a déjà lues. Données disponibles : <?= nf(count($all['days'])) ?> jours entre le <?= e(date_fr($all['from'])) ?> et le <?= e(date_fr($all['to'])) ?>. Les autres jours n'ont pas de données.</p>
    <form class="range" method="get" action="usage.php#tokens">
      <label>Du <input type="date" name="du" value="<?= e($rangeFrom) ?>" min="<?= e($all['from']) ?>" max="<?= e($today) ?>"></label>
      <label>au <input type="date" name="au" value="<?= e($rangeTo) ?>" min="<?= e($all['from']) ?>" max="<?= e($today) ?>"></label>
      <button type="submit">Recalculer</button>
      <?php foreach ($presets as $label => $start): ?>
        <a href="usage.php?du=<?= e($start) ?>&amp;au=<?= e($today) ?>#tokens"<?= $rangeFrom === $start && $rangeTo === $today ? ' aria-current="true"' : '' ?>><?= e($label) ?></a>
      <?php endforeach; ?>
      <a href="usage.php#tokens"<?= $filtered ? '' : ' aria-current="true"' ?>>Toute la période</a>
    </form>
    <?php if ($tokens['from'] === ''): ?>
      <?php
      // Jours les plus proches qui ont des données, de part et d'autre de la période demandée.
      $before = array_filter(array_keys($all['days']), static fn($day) => $day < ($rangeFrom !== '' ? $rangeFrom : $rangeTo));
      $after = array_filter(array_keys($all['days']), static fn($day) => $day > ($rangeTo !== '' ? $rangeTo : $rangeFrom));
      $nearest = array_map('date_fr', array_filter([$before ? max($before) : '', $after ? min($after) : '']));
      ?>
      <p class="note"><?= e($period) ?> : aucune réponse de Claude dans les données disponibles. <?= $nearest ? 'Jours les plus proches qui en contiennent : ' . e(implode(' et ', $nearest)) . '.' : '' ?></p>
    <?php else: ?>
    <p class="period"><strong><?= e($period) ?></strong> : <?= nf($tokens['sessions']) ?> sessions et <?= nf($tokens['total'][4]) ?> réponses.</p>
    <dl class="facts plain">
      <div><dt>Générés par Claude</dt><dd><?= e(short_number($tokens['total'][1])) ?></dd></div>
      <div><dt>Envoyés hors cache</dt><dd><?= e(short_number($tokens['total'][0])) ?></dd></div>
      <div><dt>Écrits dans le cache</dt><dd><?= e(short_number($tokens['total'][2])) ?></dd></div>
      <div><dt>Relus depuis le cache</dt><dd><?= e(short_number($tokens['total'][3])) ?></dd></div>
      <div><dt>Coût équivalent API</dt><dd><?= e(cost_fr($tokens['total'][6])) ?></dd></div>
    </dl>
    <p class="note">Le coût équivalent API est ce qu'auraient coûté ces tokens s'ils avaient été facturés à l'unité, aux tarifs publics de l'API Claude relevés le <?= e(date_fr(MODEL_PRICES_DATE)) ?>. Ces tarifs sont en dollars ; les montants sont convertis en euros au cours de la Banque centrale européenne du <?= e(date_fr(EUR_RATE_DATE)) ?>, soit <?= e(number_format(USD_PER_EUR, 4, ',', '')) ?> $ pour 1 €. Avec un abonnement, vous ne payez pas ce montant.</p>
    <h3 class="sub">Tokens générés par jour<?= $filtered ? '' : ', sur six semaines' ?></h3>
    <div class="scroll"><?= svg_columns($outputByDay, $dayTicks, 'short_number', 'Tokens générés par jour') ?></div>
    <p class="note">Les dates sous l'axe sont les <?= $monthTicks ? 'premiers du mois' : 'lundis' ?>.</p>

    <h3 class="sub">Par modèle</h3>
    <div class="scroll">
      <table>
        <thead><tr><th scope="col">Modèle</th><th scope="col" class="num">Réponses</th><th scope="col" class="num">Générés</th><th scope="col" class="num">Envoyés hors cache</th><th scope="col" class="num">Écrits dans le cache</th><th scope="col" class="num">Relus depuis le cache</th><th scope="col" class="num">Coût équivalent API</th></tr></thead>
        <tbody>
        <?php foreach ($tokens['models'] as $model => $row): ?>
          <tr>
            <th scope="row"><code><?= e($model) ?></code></th>
            <td class="num"><?= nf($row[4]) ?></td>
            <td class="num strong"><?= nf($row[1]) ?></td>
            <td class="num"><?= nf($row[0]) ?></td>
            <td class="num"><?= nf($row[2]) ?></td>
            <td class="num"><?= nf($row[3]) ?></td>
            <td class="num"><?= in_array($model, $tokens['unpriced'], true) ? '–' : e(cost_fr($row[6])) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot>
          <tr>
            <th scope="row">Total</th>
            <td class="num"><?= nf($tokens['total'][4]) ?></td>
            <td class="num"><?= nf($tokens['total'][1]) ?></td>
            <td class="num"><?= nf($tokens['total'][0]) ?></td>
            <td class="num"><?= nf($tokens['total'][2]) ?></td>
            <td class="num"><?= nf($tokens['total'][3]) ?></td>
            <td class="num"><?= e(cost_fr($tokens['total'][6])) ?></td>
          </tr>
        </tfoot>
      </table>
    </div>

    <h3 class="sub">Par projet</h3>
    <div class="scroll">
      <table>
        <thead><tr><th scope="col">Dossier</th><th scope="col" class="num">Sessions</th><th scope="col" class="num">Réponses</th><th scope="col" class="num">Générés</th><th scope="col" class="num">Relus depuis le cache</th><th scope="col" class="num">Coût équivalent API</th></tr></thead>
        <tbody>
        <?php foreach (array_slice($tokens['projects'], 0, 15, true) as $path => $project): ?>
          <tr>
            <th scope="row"><code><?= e(short_path($path)) ?></code></th>
            <td class="num"><?= nf($project['sessions']) ?></td>
            <td class="num"><?= nf($project['tokens'][4]) ?></td>
            <td class="num strong"><?= nf($project['tokens'][1]) ?></td>
            <td class="num"><?= nf($project['tokens'][3]) ?></td>
            <td class="num"><?= e(cost_fr($project['tokens'][6])) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot>
          <tr>
            <th scope="row">Total<?= count($tokens['projects']) > 15 ? ' des ' . count($tokens['projects']) . ' dossiers, dont ceux qui ne sont pas affichés' : '' ?></th>
            <td class="num"><?= nf($tokens['sessions']) ?></td>
            <td class="num"><?= nf($tokens['total'][4]) ?></td>
            <td class="num"><?= nf($tokens['total'][1]) ?></td>
            <td class="num"><?= nf($tokens['total'][3]) ?></td>
            <td class="num"><?= e(cost_fr($tokens['total'][6])) ?></td>
          </tr>
        </tfoot>
      </table>
    </div>
    <p class="note">Les sessions reprises ou dupliquées peuvent être comptées deux fois. Le coût équivalent ne tient pas compte du mode rapide, des recherches web facturées à la requête, ni du tarif majoré de Haiku 5.5 au-delà de 100 000 tokens par requête.</p>
    <?php if ($tokens['unpriced']): ?>
      <p class="note"><strong>Tarif inconnu.</strong> Ces modèles ne sont pas dans la grille et ne comptent pas dans le coût : <?= e(implode(', ', $tokens['unpriced'])) ?>.</p>
    <?php endif; ?>
    <?php endif; ?>
    <?php if (!$store): ?>
      <p class="note"><strong>Mémoire indisponible.</strong> Le fichier <code>_data/usage.sqlite</code>, à côté du dossier du site, n'a pas pu être ouvert (dossier non accessible en écriture, ou extension PDO SQLite absente) : la page relit toutes les transcriptions à chaque affichage et perd les chiffres de celles que Claude Code efface.</p>
    <?php endif; ?>
    <?php else: ?>
      <p class="note">Aucune transcription dans <code>~/.claude/projects</code>.</p>
    <?php endif; ?>
  </section>

  <section id="outils">
    <h2>Outils</h2>
    <p class="lede">Les outils que Claude a le plus appelés. Période affichée, choisie dans la section Tokens : <?= e(lcfirst($period)) ?>.</p>
    <?= $tools ? bar_rows($tools, 'nf', 'Outil', 'Appels') : '<p class="note">Aucun appel d\'outil relevé sur cette période.</p>' ?>
  </section>

  <section id="skills">
    <h2>Skills</h2>
    <p class="lede">Les skills et commandes les plus utilisés depuis l'installation, d'après le compteur de Claude Code.</p>
    <?= $skills ? bar_rows($skills, 'nf', 'Skill', 'Utilisations') : '<p class="note">Aucune utilisation relevée.</p>' ?>
  </section>
</main>

<footer>
  <div class="wrap">Page générée le <?= e(date_fr(date('c'))) ?> à <?= date('H:i') ?> à partir de <code>~/.claude/history.jsonl</code>, des transcriptions de <code>~/.claude/projects</code> et de la mémoire d'usage. Rechargez-la pour la mettre à jour.</div>
</footer>
</body>
</html>
