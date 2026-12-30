<?php
/**
 * Données d'usage de Claude Code, lues dans ~/.claude.
 * Les transcriptions sont lourdes : leurs agrégats sont mis en cache hors racine web.
 */

/** Messages envoyés, d'après ~/.claude/history.jsonl (une ligne par message). */
function usage_history(string $claude): array
{
    $days = [];
    $projects = [];
    $hours = array_fill(0, 24, 0);
    $sessions = [];
    $total = 0;

    $fh = @fopen($claude . '/history.jsonl', 'r');
    if ($fh) {
        while (($line = fgets($fh)) !== false) {
            $entry = json_decode($line, true);
            if (!isset($entry['timestamp'])) {
                continue;
            }
            $time = intdiv((int) $entry['timestamp'], 1000);
            $day = date('Y-m-d', $time);
            $days[$day] = ($days[$day] ?? 0) + 1;
            $hours[(int) date('G', $time)]++;
            $total++;
            if (!empty($entry['project'])) {
                $projects[$entry['project']] = ($projects[$entry['project']] ?? 0) + 1;
            }
            if (!empty($entry['sessionId'])) {
                $sessions[$entry['sessionId']] = true;
            }
        }
        fclose($fh);
    }
    ksort($days);
    arsort($projects);

    return [
        'days' => $days, 'projects' => $projects, 'hours' => $hours,
        'sessions' => count($sessions), 'total' => $total,
        'from' => array_key_first($days) ?? '', 'to' => array_key_last($days) ?? '',
    ];
}

/** Date du relevé des tarifs ci-dessous : à mettre à jour avec eux. */
const MODEL_PRICES_DATE = '2026-12-30';

/**
 * Tarifs publics de l'API Claude, en dollars par million de tokens : [entrée, sortie, lecture du cache].
 * L'écriture dans le cache vaut 1,25 fois l'entrée (durée de 5 minutes) ou 2 fois (durée d'une heure).
 */
const MODEL_PRICES = [
    'claude-fable-5-2' => [8, 40, 0.2],
    'claude-mythos-5-2' => [8, 40, 0.2],
    'claude-fable-5-1' => [10, 50, 0.25],
    'claude-mythos-5-1' => [10, 50, 0.25],
    'claude-fable-5' => [10, 50, 1],
    'claude-mythos-5' => [10, 50, 1],
    'claude-opus-5-6' => [4, 20, 0.2],
    'claude-opus-5-5' => [4, 20, 0.2],
    'claude-opus-5' => [5, 25, 0.5],
    'claude-opus-4-8' => [5, 25, 0.5],
    'claude-opus-4-7' => [5, 25, 0.5],
    'claude-opus-4-6' => [5, 25, 0.5],
    'claude-sonnet-5-6' => [2, 10, 0.1],
    'claude-sonnet-5-5' => [2, 10, 0.1],
    'claude-sonnet-5' => [2, 10, 0.2],
    'claude-sonnet-4-6' => [3, 15, 0.3],
    'claude-haiku-5-5' => [0.1, 0.5, 0.01],
    'claude-haiku-4-5' => [1, 5, 0.1],
];

/** Cours de référence de la Banque centrale européenne (dollars pour un euro) et sa date : à mettre à jour ensemble. */
const USD_PER_EUR = 1.1181;
const EUR_RATE_DATE = '2026-10-12';

/** Coût en dollars -> « 433 € (484 $) », converti au cours USD_PER_EUR. */
function cost_fr(float $dollars): string
{
    return money_fr($dollars / USD_PER_EUR, '€') . ' (' . money_fr($dollars) . ')';
}

/**
 * Version de la lecture des transcriptions : l'augmenter quand parse_transcript() change,
 * pour que les transcriptions encore présentes soient relues. Celles qui ont été effacées gardent leurs anciens chiffres.
 */
const USAGE_STORE_VERSION = 1;

/**
 * Tables de la mémoire d'usage : une ligne par transcription, puis par jour et par modèle ou par outil.
 * Les mêmes instructions sont consignées dans _release/ pour une création à la main.
 */
const USAGE_SCHEMA = [
    'CREATE TABLE IF NOT EXISTS transcripts (
        path TEXT PRIMARY KEY, mtime INTEGER NOT NULL, size INTEGER NOT NULL, cwd TEXT NOT NULL
    ) WITHOUT ROWID',
    'CREATE TABLE IF NOT EXISTS tokens (
        path TEXT NOT NULL, day TEXT NOT NULL, model TEXT NOT NULL,
        input INTEGER NOT NULL, output INTEGER NOT NULL, cache_write INTEGER NOT NULL, cache_read INTEGER NOT NULL,
        responses INTEGER NOT NULL, cache_write_1h INTEGER NOT NULL,
        PRIMARY KEY (path, day, model)
    ) WITHOUT ROWID',
    'CREATE TABLE IF NOT EXISTS tools (
        path TEXT NOT NULL, day TEXT NOT NULL, tool TEXT NOT NULL, calls INTEGER NOT NULL,
        PRIMARY KEY (path, day, tool)
    ) WITHOUT ROWID',
];

/**
 * Ouvre la mémoire d'usage (fichier SQLite hors racine web) et crée ses tables au besoin.
 * Renvoie null si elle est indisponible : extension absente ou dossier non accessible en écriture.
 */
function usage_store(string $file): ?PDO
{
    if (!extension_loaded('pdo_sqlite')) {
        return null;
    }
    try {
        @mkdir(dirname($file), 0700, true);
        $db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
        foreach (USAGE_SCHEMA as $sql) {
            $db->exec($sql);
        }
        if ((int) $db->query('PRAGMA user_version')->fetchColumn() !== USAGE_STORE_VERSION) {
            $db->exec('UPDATE transcripts SET mtime = 0');
            $db->exec('PRAGMA user_version = ' . USAGE_STORE_VERSION);
        }
        return $db;
    } catch (PDOException $e) {
        return null;
    }
}

/**
 * Coût en dollars d'une ligne d'agrégats [entrée, sortie, écrit, relu, réponses, écrit pour une heure]
 * si ces tokens étaient facturés à l'unité. Renvoie null pour un modèle absent de la grille.
 */
function usage_cost(string $model, array $row): ?float
{
    $price = MODEL_PRICES[preg_replace('/-\d{8}\z/', '', $model)] ?? null;
    if ($price === null) {
        return null;
    }
    [$input, $output, $read] = $price;
    $hour = min($row[5] ?? 0, $row[2]);

    return ($row[0] * $input + $row[1] * $output + ($row[2] - $hour) * $input * 1.25 + $hour * $input * 2 + $row[3] * $read) / 1e6;
}

/**
 * Agrégats d'une transcription : tokens par jour et par modèle ('d'), outils appelés par jour ('t'), dossier ('cwd').
 * Une même réponse est écrite sur plusieurs lignes : on ne garde que la dernière par identifiant.
 */
function parse_transcript(string $file): array
{
    $messages = [];
    $tools = [];
    $cwd = '';

    $fh = @fopen($file, 'r');
    if (!$fh) {
        return ['d' => [], 't' => [], 'cwd' => ''];
    }
    while (($line = fgets($fh)) !== false) {
        if (strpos($line, '"assistant"') === false) {
            continue;
        }
        $entry = json_decode($line, true);
        $message = $entry['message'] ?? null;
        if (($entry['type'] ?? '') !== 'assistant' || !is_array($message)) {
            continue;
        }
        if ($cwd === '') {
            $cwd = (string) ($entry['cwd'] ?? '');
        }
        $day = date('Y-m-d', strtotime((string) ($entry['timestamp'] ?? 'now')));
        foreach ((array) ($message['content'] ?? []) as $block) {
            if (is_array($block) && ($block['type'] ?? '') === 'tool_use' && isset($block['id'])) {
                $tools[$block['id']] = [$day, (string) ($block['name'] ?? '?')];
            }
        }
        $usage = $message['usage'] ?? null;
        $model = (string) ($message['model'] ?? '');
        if (!is_array($usage) || $model === '' || $model[0] === '<') {
            continue;
        }
        $messages[$message['id'] ?? $entry['uuid'] ?? count($messages)] = [
            $day,
            $model,
            (int) ($usage['input_tokens'] ?? 0),
            (int) ($usage['output_tokens'] ?? 0),
            (int) ($usage['cache_creation_input_tokens'] ?? 0),
            (int) ($usage['cache_read_input_tokens'] ?? 0),
            (int) ($usage['cache_creation']['ephemeral_1h_input_tokens'] ?? 0),
        ];
    }
    fclose($fh);

    $days = [];
    foreach ($messages as [$day, $model, $in, $out, $write, $read, $hour]) {
        $sum = $days[$day][$model] ?? [0, 0, 0, 0, 0, 0];
        $days[$day][$model] = [$sum[0] + $in, $sum[1] + $out, $sum[2] + $write, $sum[3] + $read, $sum[4] + 1, $sum[5] + $hour];
    }
    $calls = [];
    foreach ($tools as [$day, $name]) {
        $calls[$day][$name] = ($calls[$day][$name] ?? 0) + 1;
    }
    return ['d' => $days, 't' => $calls, 'cwd' => $cwd];
}

/**
 * Agrégats par transcription. Avec la mémoire, seules les transcriptions nouvelles ou modifiées sont relues,
 * et celles que Claude Code a effacées du disque gardent leurs chiffres. Sans elle, tout est relu à chaque appel.
 */
function usage_transcripts(string $claude, ?PDO $db): array
{
    $root = $claude . '/projects';
    $known = [];
    if ($db) {
        foreach ($db->query('SELECT path, mtime, size FROM transcripts') as $row) {
            $known[$row['path']] = [(int) $row['mtime'], (int) $row['size']];
        }
    }

    $changed = [];
    if (is_dir($root)) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (!$f->isFile() || $f->getExtension() !== 'jsonl') {
                continue;
            }
            $path = $f->getPathname();
            if (($known[$path] ?? null) !== [$f->getMTime(), $f->getSize()]) {
                $changed[$path] = parse_transcript($path) + ['m' => $f->getMTime(), 's' => $f->getSize()];
            }
        }
    }
    if (!$db) {
        return $changed;
    }

    if ($changed) {
        try {
            $db->beginTransaction();
            $forget = [$db->prepare('DELETE FROM tokens WHERE path = ?'), $db->prepare('DELETE FROM tools WHERE path = ?')];
            $file = $db->prepare('INSERT OR REPLACE INTO transcripts (path, mtime, size, cwd) VALUES (?, ?, ?, ?)');
            $token = $db->prepare('INSERT INTO tokens VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $tool = $db->prepare('INSERT INTO tools VALUES (?, ?, ?, ?)');
            foreach ($changed as $path => $data) {
                $forget[0]->execute([$path]);
                $forget[1]->execute([$path]);
                $file->execute([$path, $data['m'], $data['s'], $data['cwd']]);
                foreach ($data['d'] as $day => $byModel) {
                    foreach ($byModel as $model => $row) {
                        $token->execute([$path, $day, $model, ...$row]);
                    }
                }
                foreach ($data['t'] as $day => $byTool) {
                    foreach ($byTool as $name => $calls) {
                        $tool->execute([$path, $day, $name, $calls]);
                    }
                }
            }
            $db->commit();
        } catch (PDOException $e) {
            // Écriture impossible (base verrouillée, disque plein) : l'affichage reste juste, la mémoire sera complétée plus tard.
            if ($db->inTransaction()) {
                $db->rollBack();
            }
        }
    }

    $files = [];
    foreach ($db->query('SELECT path, cwd FROM transcripts') as $row) {
        $files[$row['path']] = ['d' => [], 't' => [], 'cwd' => $row['cwd']];
    }
    foreach ($db->query('SELECT * FROM tokens', PDO::FETCH_NUM) as $row) {
        $files[$row[0]]['d'][$row[1]][$row[2]] = array_map('intval', array_slice($row, 3));
    }
    foreach ($db->query('SELECT * FROM tools', PDO::FETCH_NUM) as $row) {
        $files[$row[0]]['t'][$row[1]][$row[2]] = (int) $row[3];
    }

    return $changed + $files;
}

/**
 * Tokens, coûts et outils tirés des agrégats de usage_transcripts(), sur toute la période
 * ou entre deux jours inclus (AAAA-MM-JJ, chaîne vide pour une borne ouverte).
 */
function usage_tokens(array $files, string $root, string $from = '', string $to = ''): array
{
    $add = static function (array $sum, array $row): array {
        foreach ($row as $i => $value) {
            $sum[$i] = ($sum[$i] ?? 0) + $value;
        }
        return $sum;
    };
    $days = [];
    $models = [];
    $projects = [];
    $tools = [];
    $unpriced = [];
    $sessions = 0;
    foreach ($files as $path => $file) {
        $within = static fn($day) => ($from === '' || $day >= $from) && ($to === '' || $day <= $to);
        foreach (array_filter($file['t'], $within, ARRAY_FILTER_USE_KEY) as $byTool) {
            foreach ($byTool as $tool => $count) {
                $tools[$tool] = ($tools[$tool] ?? 0) + $count;
            }
        }
        $inRange = array_filter($file['d'], $within, ARRAY_FILTER_USE_KEY);
        if (!$inRange) {
            continue;
        }
        $main = dirname($path, 2) === $root;
        $sessions += $main ? 1 : 0;
        $project = $file['cwd'] !== '' ? $file['cwd'] : basename(dirname($path));
        $projects[$project] ??= ['tokens' => [], 'sessions' => 0];
        $projects[$project]['sessions'] += $main ? 1 : 0;
        foreach ($inRange as $day => $byModel) {
            foreach ($byModel as $model => $row) {
                // Le coût se calcule ici, tant que le modèle est connu : il devient la septième valeur de la ligne.
                $cost = usage_cost($model, $row);
                if ($cost === null) {
                    $unpriced[$model] = true;
                }
                $row[6] = (float) $cost;
                $days[$day] = $add($days[$day] ?? [], $row);
                $models[$model] = $add($models[$model] ?? [], $row);
                $projects[$project]['tokens'] = $add($projects[$project]['tokens'], $row);
            }
        }
    }
    ksort($days);
    uasort($models, static fn($a, $b) => $b[1] <=> $a[1]);
    uasort($projects, static fn($a, $b) => $b['tokens'][1] <=> $a['tokens'][1]);
    arsort($tools);

    return [
        'days' => $days, 'models' => $models, 'projects' => $projects, 'tools' => $tools,
        'sessions' => $sessions, 'total' => array_reduce($days, $add, [0, 0, 0, 0, 0, 0, 0]),
        'unpriced' => array_keys($unpriced),
        'from' => array_key_first($days) ?? '', 'to' => array_key_last($days) ?? '',
    ];
}

/** Complète une série par jour avec des zéros, de $from à $to inclus. */
function fill_days(array $days, string $from, string $to): array
{
    $out = [];
    for ($t = strtotime($from . ' 12:00'); $t <= strtotime($to . ' 12:00'); $t += 86400) {
        $day = date('Y-m-d', $t);
        $out[$day] = $days[$day] ?? 0;
    }
    return $out;
}
