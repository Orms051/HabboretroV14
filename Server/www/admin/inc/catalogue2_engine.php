<?php
/* =====================================================================
 * admin/inc/catalogue2_engine.php  —  Moteur snapshot / restauration
 * ---------------------------------------------------------------------
 * ÉTAPE 0B. Fichier DORMANT : aucune route ni UI ne l'appelle encore.
 * Testé EXCLUSIVEMENT sur les tables sandbox (*_sbx).
 *
 * PROTECTIONS :
 *  - Liste blanche STRICTE des environnements -> noms de tables en dur.
 *    Aucun préfixe libre ne peut viser le LIVE.
 *  - Le mode 'live' est BLOQUÉ au niveau code tant que la constante
 *    CAT_ENGINE_ALLOW_LIVE n'est pas définie (non définie en 0B).
 *  - Les snapshots portent env ('sandbox' / 'live') : jamais mélangés.
 *  - MAX(id)+1 des catégories sérialisé sous le verrou catalogue_publish
 *    (SELECT ... FOR UPDATE NOWAIT).
 * ===================================================================== */

/** Résout un env autorisé en jeu de tables concret (liste blanche stricte). */
function cat_env_tables(string $env): array {
    static $W = [
        'live'    => ['pages' => 'catalogue_pages',     'items' => 'catalogue_items',     'packages' => 'catalogue_packages'],
        'sandbox' => ['pages' => 'catalogue_pages_sbx', 'items' => 'catalogue_items_sbx', 'packages' => 'catalogue_packages_sbx'],
    ];
    if (!isset($W[$env])) {
        throw new InvalidArgumentException("cat_engine: environnement inconnu « $env » (seuls 'sandbox'/'live' sont admis).");
    }
    if ($env === 'live' && !defined('CAT_ENGINE_ALLOW_LIVE')) {
        throw new RuntimeException("cat_engine: moteur LIVE désactivé (étape 0B). Aucune opération possible sur le LIVE.");
    }
    return $W[$env];
}

/** Colonne d'identité IMMUABLE par type (clé métier distincte de l'id, pour
 *  détecter une réutilisation d'id sans écraser en aveugle). */
function cat_identity_col(string $kind): ?string {
    return ['pages' => 'name_index', 'items' => 'sale_code', 'packages' => 'salecode'][$kind] ?? null;
}

/** Sauvegarde complète (pages + items + packages) -> cat_snapshots. Renvoie l'id. */
function cat_snapshot(PDO $pdo, string $env, string $reason = 'manual', ?string $label = null, ?int $author = null): int {
    $t = cat_env_tables($env);
    $payload = ['env' => $env, 'at' => date('c'), 'counts' => [], 'tables' => []];
    foreach ($t as $kind => $table) {
        $rows = $pdo->query("SELECT * FROM `$table`")->fetchAll(PDO::FETCH_ASSOC);
        $payload['tables'][$kind] = $rows;
        $payload['counts'][$kind] = count($rows);
    }
    $st = $pdo->prepare("INSERT INTO cat_snapshots (env, label, author_id, reason, payload_json) VALUES (?,?,?,?,?)");
    $st->execute([$env, $label, $author, $reason, json_encode($payload, JSON_UNESCAPED_UNICODE)]);
    return (int)$pdo->lastInsertId();
}

/** Alloue le prochain id de catégorie (pages NON auto-incrémentées) sous verrou.
 *  À appeler DANS une transaction qui détient déjà le verrou de publication. */
function cat_alloc_page_id(PDO $pdo, string $env): int {
    $t = cat_env_tables($env);
    $max = (int)$pdo->query("SELECT COALESCE(MAX(id),0) FROM `{$t['pages']}`")->fetchColumn();
    return $max + 1;
}

/** Acquiert le verrou de publication (échec immédiat si déjà pris). */
function cat_lock_acquire(PDO $pdo): void {
    // FOR UPDATE NOWAIT : exclusivité par verrou de ligne InnoDB, libéré en fin
    // de transaction / déconnexion. Une 2e tentative échoue tout de suite.
    $pdo->query("SELECT 1 FROM cat_locks WHERE name='catalogue_publish' FOR UPDATE NOWAIT")->fetch();
}

/**
 * Restaure l'environnement à l'état d'un snapshot.
 *  - mode 'non_destructif' : restaure/ré-insère, mais CONSERVE les lignes créées après.
 *  - mode 'complet'        : en plus, SUPPRIME les lignes créées après le snapshot.
 * Prend d'abord un snapshot de sécurité (auto_before_restore).
 * Jamais d'écrasement silencieux : conflits d'id signalés, pas appliqués.
 * Renvoie un rapport détaillé.
 */
function cat_restore(PDO $pdo, int $snapId, string $env, string $mode = 'non_destructif'): array {
    if (!in_array($mode, ['non_destructif', 'complet'], true)) {
        throw new InvalidArgumentException("cat_restore: mode « $mode » invalide.");
    }
    $t = cat_env_tables($env); // applique aussi le garde-fou LIVE

    $st = $pdo->prepare("SELECT env, payload_json FROM cat_snapshots WHERE id=?");
    $st->execute([$snapId]);
    $snap = $st->fetch(PDO::FETCH_ASSOC);
    if (!$snap) throw new RuntimeException("cat_restore: snapshot #$snapId introuvable.");
    if ($snap['env'] !== $env) {
        throw new RuntimeException("cat_restore: env du snapshot ({$snap['env']}) ≠ cible ($env). Refus.");
    }
    $payload = json_decode($snap['payload_json'], true);
    if (!is_array($payload) || empty($payload['tables'])) {
        throw new RuntimeException("cat_restore: payload du snapshot #$snapId illisible.");
    }

    // Snapshot de sécurité AVANT toute modification (la restauration est annulable).
    $safetyId = cat_snapshot($pdo, $env, 'auto_before_restore', "avant restauration du #$snapId");

    $report = ['safety_snapshot' => $safetyId, 'mode' => $mode,
               'updated' => [], 'reinserted' => [], 'deleted' => [], 'conflicts' => []];

    $pdo->beginTransaction();
    try {
        cat_lock_acquire($pdo); // sérialise (NOWAIT -> échoue vite si concurrence)

        foreach ($t as $kind => $table) {
            $idn = cat_identity_col($kind);

            $snapRows = [];
            foreach ($payload['tables'][$kind] as $r) $snapRows[(int)$r['id']] = $r;
            $curRows = [];
            foreach ($pdo->query("SELECT * FROM `$table`")->fetchAll(PDO::FETCH_ASSOC) as $r) $curRows[(int)$r['id']] = $r;

            $cols = $snapRows ? array_keys(reset($snapRows)) : ($curRows ? array_keys(reset($curRows)) : []);

            // 1) Lignes du snapshot : présentes (update) ou disparues (réinsertion).
            foreach ($snapRows as $id => $sr) {
                if (isset($curRows[$id])) {
                    $cr = $curRows[$id];
                    // Détection réutilisation d'id : identité immuable différente -> conflit.
                    if ($idn !== null && (string)($sr[$idn] ?? '') !== '' && (string)($sr[$idn] ?? '') !== (string)($cr[$idn] ?? '')) {
                        $report['conflicts'][] = ['table' => $table, 'id' => $id, 'reason' => "id réutilisé par une autre ligne",
                                                  'snapshot_' . $idn => $sr[$idn], 'actuel_' . $idn => $cr[$idn]];
                        continue; // jamais d'écrasement silencieux
                    }
                    if ($cr != $sr) { // ligne modifiée -> remise à l'identique
                        $set = []; $vals = [];
                        foreach ($cols as $c) { if ($c === 'id') continue; $set[] = "`$c`=?"; $vals[] = $sr[$c]; }
                        $vals[] = $id;
                        $pdo->prepare("UPDATE `$table` SET " . implode(',', $set) . " WHERE `id`=?")->execute($vals);
                        $report['updated'][] = ['table' => $table, 'id' => $id];
                    }
                } else {
                    // Ligne supprimée depuis le snapshot -> réinsertion avec l'ANCIEN id.
                    $chk = $pdo->prepare("SELECT 1 FROM `$table` WHERE `id`=?"); $chk->execute([$id]);
                    if ($chk->fetchColumn()) { // id occupé -> conflit, pas d'écrasement
                        $report['conflicts'][] = ['table' => $table, 'id' => $id, 'reason' => "id occupé, réinsertion refusée"];
                        continue;
                    }
                    $ins = []; $ph = []; $vals = [];
                    foreach ($cols as $c) { $ins[] = "`$c`"; $ph[] = '?'; $vals[] = $sr[$c]; }
                    $pdo->prepare("INSERT INTO `$table` (" . implode(',', $ins) . ") VALUES (" . implode(',', $ph) . ")")->execute($vals);
                    $report['reinserted'][] = ['table' => $table, 'id' => $id];
                    // Note : id auto_increment (items) -> réinsérer un ancien id (≤ compteur)
                    // n'altère pas le compteur ; aucun DDL dans la transaction.
                }
            }

            // 2) Mode complet : supprimer les lignes apparues après le snapshot.
            if ($mode === 'complet') {
                foreach ($curRows as $id => $cr) {
                    if (!isset($snapRows[$id])) {
                        $pdo->prepare("DELETE FROM `$table` WHERE `id`=?")->execute([$id]);
                        $report['deleted'][] = ['table' => $table, 'id' => $id];
                    }
                }
            }
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return $report;
}

/* =====================================================================
 * COUCHE BROUILLON  (étape 1) — édition différée, publiée atomiquement.
 * Rien n'est appliqué au LIVE tant que cat_publish() n'est pas appelé.
 * ===================================================================== */

/** Brouillon ouvert de l'admin (ou null). */
function cat_draft_current(PDO $pdo, int $authorId): ?array {
    $st = $pdo->prepare("SELECT * FROM cat_drafts WHERE author_id=? AND status='open' LIMIT 1");
    $st->execute([$authorId]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Ouvre (ou récupère) le brouillon ouvert de l'admin. Renvoie son id. */
function cat_draft_open(PDO $pdo, int $authorId, string $label = 'Brouillon'): int {
    $cur = cat_draft_current($pdo, $authorId);
    if ($cur) return (int)$cur['id'];
    try {
        $st = $pdo->prepare("INSERT INTO cat_drafts (label, author_id, status) VALUES (?,?, 'open')");
        $st->execute([$label !== '' ? $label : 'Brouillon', $authorId]);
        return (int)$pdo->lastInsertId();
    } catch (PDOException $e) { // course : un brouillon ouvert existe déjà
        $cur = cat_draft_current($pdo, $authorId);
        if ($cur) return (int)$cur['id'];
        throw $e;
    }
}

/** Jette le brouillon (ses opérations en cascade logique). Propriétaire + 'open' requis. */
function cat_draft_discard(PDO $pdo, int $draftId, int $authorId): void {
    $st = $pdo->prepare("SELECT id FROM cat_drafts WHERE id=? AND author_id=? AND status='open'");
    $st->execute([$draftId, $authorId]);
    if (!$st->fetchColumn()) throw new RuntimeException("Brouillon introuvable ou non modifiable.");
    $pdo->prepare("DELETE FROM cat_draft_items WHERE draft_id=?")->execute([$draftId]);
    $pdo->prepare("DELETE FROM cat_draft_pages WHERE draft_id=?")->execute([$draftId]);
    $pdo->prepare("DELETE FROM cat_drafts WHERE id=?")->execute([$draftId]);
}

/** Champs d'article modifiables en brouillon. */
function cat_item_fields(): array {
    return ['new_name', 'new_description', 'new_page_id', 'new_order_id', 'new_price', 'new_is_hidden'];
}

/** Ajoute/fusionne une modif d'article dans le brouillon (ne touche pas le LIVE). */
function cat_stage_item(PDO $pdo, int $draftId, string $env, int $itemId, array $fields): void {
    $t = cat_env_tables($env);
    $cur = $pdo->prepare("SELECT * FROM `{$t['items']}` WHERE id=?"); $cur->execute([$itemId]);
    $live = $cur->fetch(PDO::FETCH_ASSOC);
    if (!$live) throw new RuntimeException("Article #$itemId introuvable.");

    $ex = $pdo->prepare("SELECT * FROM cat_draft_items WHERE draft_id=? AND item_id=?"); $ex->execute([$draftId, $itemId]);
    $exist = $ex->fetch(PDO::FETCH_ASSOC) ?: null;
    $oldJson = $exist['old_json'] ?? json_encode($live, JSON_UNESCAPED_UNICODE); // baseline conservée

    $vals = [];
    foreach (cat_item_fields() as $f) {
        if (array_key_exists($f, $fields)) $vals[$f] = $fields[$f];
        elseif ($exist) $vals[$f] = $exist[$f];
        else $vals[$f] = null;
    }
    $pdo->prepare("INSERT INTO cat_draft_items (draft_id,item_id,new_name,new_description,new_page_id,new_order_id,new_price,new_is_hidden,old_json)
                   VALUES (?,?,?,?,?,?,?,?,?)
                   ON DUPLICATE KEY UPDATE new_name=VALUES(new_name),new_description=VALUES(new_description),new_page_id=VALUES(new_page_id),
                   new_order_id=VALUES(new_order_id),new_price=VALUES(new_price),new_is_hidden=VALUES(new_is_hidden)")
        ->execute([$draftId, $itemId, $vals['new_name'], $vals['new_description'], $vals['new_page_id'],
                   $vals['new_order_id'], $vals['new_price'], $vals['new_is_hidden'], $oldJson]);
    cat_draft_touch($pdo, $draftId);
}

/** Retire une modif d'article du brouillon. */
function cat_unstage_item(PDO $pdo, int $draftId, int $itemId): void {
    $pdo->prepare("DELETE FROM cat_draft_items WHERE draft_id=? AND item_id=?")->execute([$draftId, $itemId]);
    cat_draft_touch($pdo, $draftId);
}

/** Ajoute une opération de catégorie (op 'update' sur ref_id existant, ou 'create' avec temp_key). */
function cat_stage_page(PDO $pdo, int $draftId, string $env, string $op, ?int $refId, ?string $tempKey, array $fields): void {
    if (!in_array($op, ['update', 'create'], true)) throw new InvalidArgumentException("op page « $op » non gérée (étape 1).");
    $t = cat_env_tables($env);
    $cols = ['name', 'order_id', 'min_role', 'is_club_only', 'index_visible', 'image_headline', 'body'];
    $oldJson = null;
    if ($op === 'update') {
        if (!$refId) throw new RuntimeException("ref_id manquant.");
        $cur = $pdo->prepare("SELECT * FROM `{$t['pages']}` WHERE id=?"); $cur->execute([$refId]);
        $live = $cur->fetch(PDO::FETCH_ASSOC);
        if (!$live) throw new RuntimeException("Catégorie #$refId introuvable.");
        $oldJson = json_encode($live, JSON_UNESCAPED_UNICODE);
        // Fusion avec un éventuel update déjà en brouillon : ne pas perdre les autres champs
        // (ex. réordonner une catégorie déjà renommée garde le renommage).
        $ex = $pdo->prepare("SELECT * FROM cat_draft_pages WHERE draft_id=? AND op='update' AND ref_id=?");
        $ex->execute([$draftId, $refId]); $exist = $ex->fetch(PDO::FETCH_ASSOC) ?: null;
        $merged = [];
        foreach ($cols as $c) $merged[$c] = array_key_exists($c, $fields) ? $fields[$c] : ($exist[$c] ?? null);
        $fields = $merged;
        if ($exist && $exist['old_json'] !== null) $oldJson = $exist['old_json']; // garder la baseline initiale
        $pdo->prepare("DELETE FROM cat_draft_pages WHERE draft_id=? AND op='update' AND ref_id=?")->execute([$draftId, $refId]);
    }
    $intOrNull = fn($k) => isset($fields[$k]) && $fields[$k] !== null ? (int)$fields[$k] : null;
    $pdo->prepare("INSERT INTO cat_draft_pages (draft_id,ref_id,temp_key,op,name,order_id,min_role,is_club_only,index_visible,image_headline,body,old_json)
                   VALUES (?,?,?,?,?,?,?,?,?,?,?,?)")
        ->execute([$draftId, $refId, $tempKey, $op,
                   $fields['name'] ?? null, $intOrNull('order_id'), $intOrNull('min_role'),
                   $intOrNull('is_club_only'), $intOrNull('index_visible'),
                   $fields['image_headline'] ?? null, $fields['body'] ?? null, $oldJson]);
    cat_draft_touch($pdo, $draftId);
}

/** Stage la SUPPRESSION d'une catégorie. Refusée si elle contient des articles (dans le LIVE) :
 *  il faut d'abord les déplacer / fusionner. La suppression supersède tout op en attente sur cette catégorie. */
function cat_stage_page_delete(PDO $pdo, int $draftId, string $env, int $pageId): void {
    $t = cat_env_tables($env);
    $cur = $pdo->prepare("SELECT * FROM `{$t['pages']}` WHERE id=?"); $cur->execute([$pageId]);
    $live = $cur->fetch(PDO::FETCH_ASSOC);
    if (!$live) throw new RuntimeException("Catégorie #$pageId introuvable.");
    $cnt = count(cat_filter_item_ids($pdo, $env, ['cat' => $pageId]));
    if ($cnt > 0) throw new RuntimeException("La catégorie « {$live['name']} » contient $cnt article(s). Déplace-les ou fusionne-la d'abord, puis supprime-la.");
    // Une seule op par catégorie existante dans le brouillon (les 'create' ont ref_id NULL -> intacts).
    $pdo->prepare("DELETE FROM cat_draft_pages WHERE draft_id=? AND ref_id=?")->execute([$draftId, $pageId]);
    $pdo->prepare("INSERT INTO cat_draft_pages (draft_id,ref_id,temp_key,op,old_json) VALUES (?,?,?,?,?)")
        ->execute([$draftId, $pageId, null, 'delete', json_encode($live, JSON_UNESCAPED_UNICODE)]);
    cat_draft_touch($pdo, $draftId);
}

/** Stage un réordonnancement de catégories : order_id = position (0..N-1), ne stage que les changées. */
function cat_stage_reorder(PDO $pdo, int $draftId, string $env, array $orderedIds): int {
    $t = cat_env_tables($env);
    $cur = [];
    foreach ($pdo->query("SELECT id,order_id FROM `{$t['pages']}`")->fetchAll(PDO::FETCH_ASSOC) as $r) $cur[(int)$r['id']] = (int)$r['order_id'];
    $n = 0; $pos = 0;
    foreach ($orderedIds as $pid) {
        $pid = (int)$pid;
        if (!isset($cur[$pid])) continue;
        if ($cur[$pid] !== $pos) { cat_stage_page($pdo, $draftId, $env, 'update', $pid, null, ['order_id' => $pos]); $n++; }
        $pos++;
    }
    return $n;
}

function cat_unstage_page(PDO $pdo, int $draftId, int $opId): void {
    $pdo->prepare("DELETE FROM cat_draft_pages WHERE draft_id=? AND id=?")->execute([$draftId, $opId]);
    cat_draft_touch($pdo, $draftId);
}

function cat_draft_touch(PDO $pdo, int $draftId): void {
    $pdo->prepare("UPDATE cat_drafts SET updated_at=current_timestamp() WHERE id=?")->execute([$draftId]);
}

/** Opérations en attente d'un brouillon. */
function cat_draft_ops(PDO $pdo, int $draftId): array {
    $it = $pdo->prepare("SELECT * FROM cat_draft_items WHERE draft_id=? ORDER BY id"); $it->execute([$draftId]);
    $pg = $pdo->prepare("SELECT * FROM cat_draft_pages WHERE draft_id=? ORDER BY id"); $pg->execute([$draftId]);
    return ['items' => $it->fetchAll(PDO::FETCH_ASSOC), 'pages' => $pg->fetchAll(PDO::FETCH_ASSOC)];
}

/** Diff effectif (avant -> après) + conflits (LIVE modifié depuis la mise en brouillon). */
function cat_draft_diff(PDO $pdo, int $draftId, string $env = 'live'): array {
    $t = cat_env_tables($env);
    $ops = cat_draft_ops($pdo, $draftId);
    $out = ['items' => [], 'pages' => [], 'conflicts' => []];

    foreach ($ops['items'] as $op) {
        $cur = $pdo->prepare("SELECT * FROM `{$t['items']}` WHERE id=?"); $cur->execute([(int)$op['item_id']]);
        $live = $cur->fetch(PDO::FETCH_ASSOC);
        if (!$live) { $out['conflicts'][] = ['kind' => 'item', 'id' => (int)$op['item_id'], 'reason' => 'article supprimé du LIVE']; continue; }
        // conflit : le LIVE a changé depuis la capture old_json
        if ($op['old_json'] !== null) {
            $base = json_decode($op['old_json'], true);
            foreach (['name', 'description', 'page_id', 'order_id', 'price', 'is_hidden'] as $c)
                if ((string)($base[$c] ?? '') !== (string)($live[$c] ?? '')) {
                    $out['conflicts'][] = ['kind' => 'item', 'id' => (int)$op['item_id'], 'reason' => "le champ « $c » a changé dans le LIVE depuis la mise en brouillon"];
                }
        }
        $changes = [];
        $map = ['new_name' => 'name', 'new_description' => 'description', 'new_page_id' => 'page_id', 'new_order_id' => 'order_id', 'new_price' => 'price', 'new_is_hidden' => 'is_hidden'];
        foreach ($map as $nf => $lf)
            if ($op[$nf] !== null && (string)$op[$nf] !== (string)$live[$lf])
                $changes[$lf] = ['avant' => $live[$lf], 'apres' => $op[$nf]];
        if ($changes) $out['items'][] = ['id' => (int)$op['item_id'], 'sale_code' => $live['sale_code'], 'nom' => $live['name'], 'changes' => $changes];
    }

    foreach ($ops['pages'] as $op) {
        if ($op['op'] === 'create') {
            $out['pages'][] = ['op' => 'create', 'temp_key' => $op['temp_key'], 'nom' => $op['name'], 'order_id' => $op['order_id']];
            continue;
        }
        $cur = $pdo->prepare("SELECT * FROM `{$t['pages']}` WHERE id=?"); $cur->execute([(int)$op['ref_id']]);
        $live = $cur->fetch(PDO::FETCH_ASSOC);
        if (!$live) { $out['conflicts'][] = ['kind' => 'page', 'id' => (int)$op['ref_id'], 'reason' => 'catégorie supprimée du LIVE']; continue; }
        if ($op['op'] === 'delete') {
            // Suppression : refusée si la catégorie n'est plus vide (un article la référence dans le LIVE).
            $cnt = count(cat_filter_item_ids($pdo, $env, ['cat' => (int)$op['ref_id']]));
            if ($cnt > 0) $out['conflicts'][] = ['kind' => 'page', 'id' => (int)$op['ref_id'], 'reason' => "la catégorie n'est plus vide ($cnt article(s)) — suppression impossible"];
            $out['pages'][] = ['op' => 'delete', 'id' => (int)$op['ref_id'], 'nom' => $live['name']];
            continue;
        }
        if ($op['old_json'] !== null) {
            $base = json_decode($op['old_json'], true);
            foreach (['name', 'order_id', 'min_role', 'is_club_only', 'index_visible', 'image_headline', 'body'] as $c)
                if ((string)($base[$c] ?? '') !== (string)($live[$c] ?? '')) {
                    $out['conflicts'][] = ['kind' => 'page', 'id' => (int)$op['ref_id'], 'reason' => "le champ « $c » a changé dans le LIVE depuis la mise en brouillon"];
                }
        }
        $changes = [];
        foreach (['name', 'order_id', 'min_role', 'is_club_only', 'index_visible', 'image_headline', 'body'] as $c)
            if ($op[$c] !== null && (string)$op[$c] !== (string)$live[$c])
                $changes[$c] = ['avant' => $live[$c], 'apres' => $op[$c]];
        if ($changes) $out['pages'][] = ['op' => 'update', 'id' => (int)$op['ref_id'], 'nom' => $live['name'], 'changes' => $changes];
    }
    return $out;
}

/** Publie le brouillon sur l'environnement (verrou + snapshot avant modif + transaction). */
function cat_publish(PDO $pdo, int $draftId, int $authorId, string $env = 'live'): array {
    $t = cat_env_tables($env); // applique le garde-fou LIVE
    $d = $pdo->prepare("SELECT * FROM cat_drafts WHERE id=? AND author_id=? AND status='open'");
    $d->execute([$draftId, $authorId]);
    if (!$d->fetch()) throw new RuntimeException("Brouillon introuvable ou déjà publié.");

    // Refus AVANT toute écriture si conflit (jamais d'écrasement silencieux).
    $diff = cat_draft_diff($pdo, $draftId, $env);
    if (!empty($diff['conflicts'])) return ['status' => 'conflict', 'conflicts' => $diff['conflicts']];

    $report = ['status' => 'ok', 'snapshot' => null, 'items' => 0, 'pages_created' => 0, 'pages_updated' => 0, 'pages_deleted' => 0];
    $pdo->beginTransaction();
    try {
        cat_lock_acquire($pdo); // exclusivité publication (NOWAIT)
        // Snapshot de sécurité DANS la transaction, AVANT toute modif LIVE.
        $report['snapshot'] = cat_snapshot($pdo, $env, 'auto_before_publish', "avant publication brouillon #$draftId", $authorId);

        $ops = cat_draft_ops($pdo, $draftId);

        // 1) Créer les catégories -> map temp_key => nouvel id (MAX+1 sous verrou).
        $tempMap = [];
        foreach ($ops['pages'] as $op) {
            if ($op['op'] !== 'create') continue;
            $newId = cat_alloc_page_id($pdo, $env);
            $pdo->prepare("INSERT INTO `{$t['pages']}` (id,order_id,min_role,index_visible,is_club_only,name_index,link_list,name,body,image_headline)
                           VALUES (?,?,?,?,?,?,?,?,?,?)")
                ->execute([$newId, (int)($op['order_id'] ?? 0), (int)($op['min_role'] ?? 0),
                           $op['index_visible'] !== null ? (int)$op['index_visible'] : 1,
                           $op['is_club_only'] !== null ? (int)$op['is_club_only'] : 0,
                           $op['name'] ?? '', '', $op['name'] ?? '', $op['body'] ?? '', $op['image_headline'] ?? '']);
            if ($op['temp_key']) $tempMap[$op['temp_key']] = $newId;
            $report['pages_created']++;
        }

        // 2) Mettre à jour les catégories existantes (uniquement champs fournis).
        foreach ($ops['pages'] as $op) {
            if ($op['op'] !== 'update') continue;
            $cols = []; $vals = [];
            foreach (['name', 'order_id', 'min_role', 'is_club_only', 'index_visible', 'image_headline', 'body'] as $c)
                if ($op[$c] !== null) { $cols[] = "`$c`=?"; $vals[] = $op[$c]; }
            if ($cols) { $vals[] = (int)$op['ref_id']; $pdo->prepare("UPDATE `{$t['pages']}` SET " . implode(',', $cols) . " WHERE id=?")->execute($vals); $report['pages_updated']++; }
        }

        // Pages valides après créations (pour validation des CSV page_id).
        $validPages = [];
        foreach ($pdo->query("SELECT id FROM `{$t['pages']}`")->fetchAll(PDO::FETCH_COLUMN) as $pid) $validPages[(int)$pid] = true;

        // 3) Appliquer les modifs d'articles (résolution temp_key + validation CSV).
        foreach ($ops['items'] as $op) {
            $cols = []; $vals = [];
            $map = ['new_name' => 'name', 'new_description' => 'description', 'new_order_id' => 'order_id', 'new_price' => 'price', 'new_is_hidden' => 'is_hidden'];
            foreach ($map as $nf => $lf) if ($op[$nf] !== null) { $cols[] = "`$lf`=?"; $vals[] = $op[$nf]; }
            if ($op['new_page_id'] !== null) {
                $csv = cat_resolve_page_csv((string)$op['new_page_id'], $tempMap, $validPages, (int)$op['item_id']);
                $cols[] = "`page_id`=?"; $vals[] = $csv;
            }
            if ($cols) { $vals[] = (int)$op['item_id']; $pdo->prepare("UPDATE `{$t['items']}` SET " . implode(',', $cols) . " WHERE id=?")->execute($vals); $report['items']++; }
        }

        // 4) Supprimer les catégories marquées. Sécurité : re-vérification APRÈS les maj d'articles
        //    (jamais d'orphelin). Déjà disparue -> idempotent. Encore non vide -> abandon total (rollback).
        foreach ($ops['pages'] as $op) {
            if ($op['op'] !== 'delete') continue;
            $pid = (int)$op['ref_id'];
            $ex = $pdo->prepare("SELECT 1 FROM `{$t['pages']}` WHERE id=?"); $ex->execute([$pid]);
            if (!$ex->fetchColumn()) continue;
            $cnt = count(cat_filter_item_ids($pdo, $env, ['cat' => $pid]));
            if ($cnt > 0) throw new RuntimeException("Suppression refusée : la catégorie #$pid contient encore $cnt article(s).");
            $pdo->prepare("DELETE FROM `{$t['pages']}` WHERE id=?")->execute([$pid]);
            $report['pages_deleted']++;
        }

        $pdo->prepare("UPDATE cat_drafts SET status='published', updated_at=current_timestamp() WHERE id=?")->execute([$draftId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return $report;
}

/** Résout un CSV de page_id : remplace les jetons @temp_key, exige des ids numériques existants. */
function cat_resolve_page_csv(string $csv, array $tempMap, array $validPages, int $itemId): string {
    $out = [];
    foreach (array_filter(array_map('trim', explode(',', $csv)), fn($v) => $v !== '') as $tok) {
        if ($tok !== '' && $tok[0] === '@') {
            $k = substr($tok, 1);
            if (!isset($tempMap[$k])) throw new RuntimeException("Article #$itemId : catégorie temporaire « $k » non créée.");
            $out[] = (int)$tempMap[$k];
        } else {
            if (!preg_match('/^\d+$/', $tok)) throw new RuntimeException("Article #$itemId : page_id « $tok » non numérique.");
            if (!isset($validPages[(int)$tok])) throw new RuntimeException("Article #$itemId : la catégorie #$tok n'existe pas.");
            $out[] = (int)$tok;
        }
    }
    return implode(',', array_values(array_unique($out)));
}

/* =====================================================================
 * ÉDITION GROUPÉE (étape 2) — stage N articles dans le brouillon.
 * Les 3 opérations multi-catégories préservent les autres associations.
 * ===================================================================== */

/** Ids numériques d'un CSV page_id. */
function cat_csv_ids(string $csv): array {
    return array_values(array_map('intval', array_filter(array_map('trim', explode(',', $csv)), fn($v) => $v !== '')));
}

/** Construit la clause WHERE de filtrage des articles (q / catégorie / visibilité). */
function cat_item_filter(string $env, array $f): array {
    $t = cat_env_tables($env);
    $w = []; $p = [];
    $q = trim($f['q'] ?? '');
    if ($q !== '') { $w[] = '(name LIKE ? OR sale_code LIKE ?)'; $p[] = "%$q%"; $p[] = "%$q%"; }
    $cat = (int)($f['cat'] ?? 0);
    if ($cat > 0) { $w[] = '(page_id = ? OR page_id LIKE ? OR page_id LIKE ? OR page_id LIKE ?)'; $p[] = (string)$cat; $p[] = "$cat,%"; $p[] = "%,$cat"; $p[] = "%,$cat,%"; }
    $vis = $f['vis'] ?? 'all';
    if ($vis === 'shown') $w[] = 'is_hidden=0'; elseif ($vis === 'hidden') $w[] = 'is_hidden=1';
    return [$w ? 'WHERE ' . implode(' AND ', $w) : '', $p, $t['items']];
}

/** Tous les ids d'articles correspondant au filtre (pour « tout le filtre courant »). */
function cat_filter_item_ids(PDO $pdo, string $env, array $f): array {
    [$where, $params, $table] = cat_item_filter($env, $f);
    $st = $pdo->prepare("SELECT id FROM `$table` $where");
    $st->execute($params);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/** Stage une action groupée sur des articles. Renvoie le nb d'articles concernés. */
function cat_stage_items_bulk(PDO $pdo, int $draftId, string $env, array $itemIds, string $op, array $p): int {
    $t = cat_env_tables($env);
    $itemIds = array_values(array_unique(array_map('intval', $itemIds)));
    if (!$itemIds) return 0;
    $in = implode(',', array_fill(0, count($itemIds), '?'));
    $rows = $pdo->prepare("SELECT id,page_id,price,is_hidden FROM `{$t['items']}` WHERE id IN ($in)");
    $rows->execute($itemIds);
    $n = 0;
    foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $iid = (int)$r['id']; $fields = [];
        switch ($op) {
            case 'cat_set': // déplacer vers (remplace toutes les associations)
                $fields['new_page_id'] = (string)(int)$p['page_id']; break;
            case 'cat_add': { // ajouter à (préserve les autres)
                $ids = cat_csv_ids((string)$r['page_id']);
                if (!in_array((int)$p['page_id'], $ids, true)) $ids[] = (int)$p['page_id'];
                $fields['new_page_id'] = implode(',', $ids); break;
            }
            case 'cat_remove': { // retirer de (préserve les autres)
                $ids = array_values(array_filter(cat_csv_ids((string)$r['page_id']), fn($x) => $x !== (int)$p['page_id']));
                $fields['new_page_id'] = implode(',', $ids); break;
            }
            case 'price_set':  $fields['new_price'] = max(0, (int)$p['value']); break;
            case 'price_mult': $fields['new_price'] = max(0, (int)round((int)$r['price'] * (float)$p['value'])); break;
            case 'hide': $fields['new_is_hidden'] = 1; break;
            case 'show': $fields['new_is_hidden'] = 0; break;
            default: throw new InvalidArgumentException("op groupée « $op » inconnue.");
        }
        cat_stage_item($pdo, $draftId, $env, $iid, $fields);
        $n++;
    }
    return $n;
}

/* =====================================================================
 * OUTILS INTELLIGENTS (étape 4) — diagnostic + corrections 1 clic.
 * ===================================================================== */

/** Bases de sprites « cube probable » : définition avec sprite mais SANS .cct individuel dans
 *  dcr/hof_furni (hors sprites spéciaux gérés autrement, ex. floor/wallpaper/poster/pets…).
 *  Même heuristique que la page « Convertir furni » : .cct absent ≠ cube garanti → à vérifier en jeu. */
function cat_cube_sprite_bases(PDO $pdo): array {
    static $cache = null;
    if ($cache !== null) return $cache;
    $hof = dirname(dirname(__DIR__)) . '/dcr/hof_furni';
    $special = ['poster', 'photo', 'post.it', 'floor', 'wallpaper', 'door', 'doorB', 'doorC', 'doorD', 'roomdimmer', 'pets0', 'pets1', 'pets2', 'nest', 'petfood1', 'petfood2', 'petfood3', 'petfood4', 'waterbowl', 'film', 'goodie1', 'goodie2'];
    $cube = [];
    foreach ($pdo->query("SELECT DISTINCT sprite FROM items_definitions WHERE sprite IS NOT NULL AND sprite<>''")->fetchAll(PDO::FETCH_COLUMN) as $sp) {
        $base = explode('*', (string)$sp)[0];
        if ($base === '' || in_array($base, $special, true)) continue;
        if (!file_exists($hof . '/hh_furni_xx_' . $base . '.cct')) $cube[$base] = true;
    }
    return $cache = $cube;
}

/** Crée la table des marquages « à réparer » si absente (additif, hors tables catalogue_*). */
function cat_ensure_repair_flags(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS cat_repair_flags (definition_id INT NOT NULL PRIMARY KEY, note VARCHAR(255) NOT NULL DEFAULT '', created_by INT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** Marquages manuels « à réparer » : definition_id => note. */
function cat_repair_flagged(PDO $pdo): array {
    cat_ensure_repair_flags($pdo);
    $out = [];
    foreach ($pdo->query("SELECT definition_id, note FROM cat_repair_flags")->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['definition_id']] = (string)$r['note'];
    return $out;
}

/** Marque un meuble (definition_id) à réparer. */
function cat_repair_flag_set(PDO $pdo, int $defId, string $note, ?int $by): void {
    if ($defId <= 0) throw new RuntimeException("Impossible de marquer : meuble sans définition.");
    cat_ensure_repair_flags($pdo);
    $pdo->prepare("INSERT INTO cat_repair_flags (definition_id,note,created_by) VALUES (?,?,?) ON DUPLICATE KEY UPDATE note=VALUES(note)")->execute([$defId, mb_substr($note, 0, 255), $by]);
}

/** Retire le marquage « à réparer » d'un meuble. */
function cat_repair_flag_clear(PDO $pdo, int $defId): void {
    cat_ensure_repair_flags($pdo);
    $pdo->prepare("DELETE FROM cat_repair_flags WHERE definition_id=?")->execute([$defId]);
}

/** Diagnostic lecture seule : orphelins, sans-catégorie, doublons de mobis, catégories vides/doublons, mobis à réparer. */
function cat_diagnostics(PDO $pdo, string $env): array {
    $t = cat_env_tables($env);
    $pages = [];
    foreach ($pdo->query("SELECT id,name,name_index FROM `{$t['pages']}`")->fetchAll(PDO::FETCH_ASSOC) as $r) $pages[(int)$r['id']] = $r;

    $orphans = []; $emptyPage = []; $itemsPerPage = [];
    foreach ($pdo->query("SELECT id,sale_code,name,page_id FROM `{$t['items']}`")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $raw = trim((string)$r['page_id']);
        if ($raw === '') { $emptyPage[] = $r; continue; }
        $ids = cat_csv_ids($raw); $missing = [];
        foreach ($ids as $pid) { $itemsPerPage[$pid] = ($itemsPerPage[$pid] ?? 0) + 1; if (!isset($pages[$pid])) $missing[] = $pid; }
        if ($missing) { $r['missing'] = $missing; $r['valid'] = array_values(array_filter($ids, fn($x) => isset($pages[$x]))); $orphans[] = $r; }
    }
    $dupItems = [];
    foreach ($pdo->query("SELECT sale_code, COUNT(*) c, GROUP_CONCAT(id ORDER BY id) ids FROM `{$t['items']}` WHERE sale_code IS NOT NULL AND sale_code<>'' GROUP BY sale_code HAVING c>1 ORDER BY c DESC")->fetchAll(PDO::FETCH_ASSOC) as $r)
        $dupItems[] = ['sale_code' => $r['sale_code'], 'count' => (int)$r['c'], 'ids' => array_map('intval', explode(',', (string)$r['ids']))];

    $catNm = fn($pid) => isset($pages[(int)$pid]) ? (string)$pages[(int)$pid]['name'] : ('#' . (int)$pid);
    $catsOf = function (string $csv) use ($catNm) {
        $ids = cat_csv_ids($csv);
        return $ids ? implode(', ', array_map($catNm, $ids)) : '—';
    };

    // VRAIS doublons = le MÊME article vendable listé plusieurs fois = même (sale_code, item_specialspriteid).
    // La couleur/variante est dans le sale_code (ex. divider_silo1*4 beige ≠ *6 bleu = articles distincts)
    // ou dans item_specialspriteid (ex. les 31 couleurs de papier peint, même sale_code « wallpaper »). Donc non flaggés.
    $dupMobis = [];
    foreach ($pdo->query("SELECT ci.sale_code, ci.item_specialspriteid, COUNT(*) c,
                                 GROUP_CONCAT(ci.id ORDER BY ci.id) ids,
                                 GROUP_CONCAT(DISTINCT ci.name ORDER BY ci.id SEPARATOR ' | ') noms,
                                 MAX(d.sprite) sprite, MAX(ci.definition_id) definition_id
                          FROM `{$t['items']}` ci LEFT JOIN items_definitions d ON d.id=ci.definition_id
                          WHERE ci.sale_code IS NOT NULL AND ci.sale_code<>''
                          GROUP BY ci.sale_code, ci.item_specialspriteid HAVING c>1 ORDER BY c DESC")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $ids = array_map('intval', explode(',', (string)$r['ids']));
        // Catégorie(s) de chaque exemplaire + si doublon dans la MÊME catégorie.
        $articles = []; $allCatIds = [];
        foreach ($ids as $iid) {
            $pq = $pdo->prepare("SELECT page_id FROM `{$t['items']}` WHERE id=?"); $pq->execute([$iid]);
            $pgcsv = (string)$pq->fetchColumn();
            $articles[] = ['id' => $iid, 'cats' => $catsOf($pgcsv)];
            foreach (cat_csv_ids($pgcsv) as $c) $allCatIds[$c] = ($allCatIds[$c] ?? 0) + 1;
        }
        $sameCat = false; foreach ($allCatIds as $cnt) if ($cnt > 1) $sameCat = true;
        $dupMobis[] = ['sale_code' => (string)$r['sale_code'], 'special' => (int)$r['item_specialspriteid'],
                       'definition_id' => (int)$r['definition_id'], 'count' => (int)$r['c'], 'ids' => $ids,
                       'articles' => $articles, 'same_cat' => $sameCat, 'noms' => (string)$r['noms'], 'sprite' => (string)$r['sprite']];
    }

    // MOBIS À RÉPARER : articles (hors packs) sans définition valide, sans sprite, sprite « cube probable »,
    // OU meuble marqué manuellement à réparer (cube en jeu malgré .cct présent — non détectable autrement).
    $cubeBases = cat_cube_sprite_bases($pdo);
    $flagged = cat_repair_flagged($pdo);
    $brokenMobis = [];
    foreach ($pdo->query("SELECT ci.id,ci.sale_code,ci.name,ci.page_id,ci.is_hidden,ci.is_package,ci.definition_id,d.id AS defid,d.sprite
                          FROM `{$t['items']}` ci LEFT JOIN items_definitions d ON d.id=ci.definition_id")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ((int)$r['is_package'] === 1) continue; // un pack n'a pas de meuble unique
        $defId = (int)$r['definition_id']; $reason = null; $source = 'auto'; $sprite = (string)($r['sprite'] ?? '');
        if ($r['defid'] === null) $reason = 'sans définition de meuble';
        elseif ($sprite === '') $reason = 'sprite manquant';
        else { $base = explode('*', $sprite)[0]; if ($base !== '' && isset($cubeBases[$base])) { $reason = 'cube probable (.cct absent)'; $sprite = $base; } }
        if ($reason === null && $defId > 0 && isset($flagged[$defId])) { $reason = 'marqué à réparer' . ($flagged[$defId] !== '' ? ' — ' . $flagged[$defId] : ''); $source = 'manuel'; }
        elseif ($reason !== null && $defId > 0 && isset($flagged[$defId])) $source = 'manuel+auto';
        if ($reason !== null) $brokenMobis[] = ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'sale_code' => (string)$r['sale_code'],
                                                'page_id' => (string)$r['page_id'], 'cats' => $catsOf((string)$r['page_id']), 'is_hidden' => (int)$r['is_hidden'],
                                                'reason' => $reason, 'sprite' => $sprite, 'definition_id' => $defId, 'source' => $source];
    }

    $emptyCats = [];
    foreach ($pages as $pid => $pg) if (($itemsPerPage[$pid] ?? 0) === 0) $emptyCats[] = ['id' => $pid, 'name' => $pg['name']];
    $dupCats = []; $byIndex = [];
    foreach ($pages as $pid => $pg) { $k = trim((string)$pg['name_index']); if ($k !== '') $byIndex[$k][] = $pid; }
    foreach ($byIndex as $k => $idsx) if (count($idsx) > 1) $dupCats[] = ['name_index' => $k, 'ids' => $idsx];

    return compact('orphans', 'emptyPage', 'dupItems', 'dupMobis', 'brokenMobis', 'emptyCats', 'dupCats');
}

/** Ids des articles « à réparer » (pour masquage groupé). */
function cat_broken_item_ids(PDO $pdo, string $env): array {
    $d = cat_diagnostics($pdo, $env);
    return array_values(array_unique(array_map(fn($b) => (int)$b['id'], $d['brokenMobis'])));
}

/** Nettoie les orphelins : page_id = uniquement les catégories valides (retire les inexistantes). */
function cat_stage_clean_orphans(PDO $pdo, int $draftId, string $env): int {
    $diag = cat_diagnostics($pdo, $env);
    $n = 0;
    foreach ($diag['orphans'] as $o) {
        cat_stage_item($pdo, $draftId, $env, (int)$o['id'], ['new_page_id' => implode(',', $o['valid'])]);
        $n++;
    }
    return $n;
}

/** Ids des articles orphelins + sans catégorie (pour déplacement groupé). */
function cat_orphan_ids(PDO $pdo, string $env): array {
    $diag = cat_diagnostics($pdo, $env);
    return array_values(array_unique(array_merge(
        array_map(fn($o) => (int)$o['id'], $diag['orphans']),
        array_map(fn($o) => (int)$o['id'], $diag['emptyPage'])
    )));
}

/** Fusionne la catégorie $fromId dans $toId : chaque article de A reçoit B et perd A
 *  (les autres associations sont préservées). Masque A en option. Renvoie le nb d'articles. */
function cat_stage_merge_categories(PDO $pdo, int $draftId, string $env, int $fromId, int $toId, bool $hideSource = true): int {
    if ($fromId === $toId) throw new RuntimeException("Catégories source et cible identiques.");
    $t = cat_env_tables($env);
    foreach ([$fromId, $toId] as $pid) {
        $c = $pdo->prepare("SELECT 1 FROM `{$t['pages']}` WHERE id=?"); $c->execute([$pid]);
        if (!$c->fetchColumn()) throw new RuntimeException("Catégorie #$pid introuvable.");
    }
    $ids = cat_filter_item_ids($pdo, $env, ['cat' => $fromId]);
    $n = 0;
    foreach ($ids as $iid) {
        $row = $pdo->prepare("SELECT page_id FROM `{$t['items']}` WHERE id=?"); $row->execute([$iid]);
        $new = cat_csv_ids((string)$row->fetchColumn());
        if (!in_array($toId, $new, true)) $new[] = $toId;              // ajouter B
        $new = array_values(array_filter($new, fn($x) => $x !== $fromId)); // retirer A
        cat_stage_item($pdo, $draftId, $env, $iid, ['new_page_id' => implode(',', $new)]);
        $n++;
    }
    if ($hideSource) cat_stage_page($pdo, $draftId, $env, 'update', $fromId, null, ['index_visible' => 0]);
    return $n;
}

/* =====================================================================
 * EXPORT (étape 8) — téléchargement LECTURE SEULE. N'écrit jamais.
 * ===================================================================== */

/** Export JSON complet (pages + items + packages) — structure ré-importable. */
function cat_export_json(PDO $pdo, string $env): string {
    $t = cat_env_tables($env);
    $payload = ['format' => 'habboretro-catalogue', 'version' => 1, 'env' => $env, 'at' => date('c'), 'tables' => []];
    foreach ($t as $kind => $table) $payload['tables'][$kind] = $pdo->query("SELECT * FROM `$table`")->fetchAll(PDO::FETCH_ASSOC);
    return (string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
}

/** Export CSV des articles (lisible tableur) : id, sale_code, nom, page_id, catégories, prix, masqué.
 *  Séparateur « ; » (Excel FR) ; le champ catégories utilise « | » pour éviter toute collision. */
function cat_export_csv_items(PDO $pdo, string $env): string {
    $t = cat_env_tables($env);
    $pages = [];
    foreach ($pdo->query("SELECT id,name FROM `{$t['pages']}`")->fetchAll(PDO::FETCH_ASSOC) as $r) $pages[(int)$r['id']] = (string)$r['name'];
    $fh = fopen('php://temp', 'r+');
    fputcsv($fh, ['id', 'sale_code', 'nom', 'page_id', 'categories', 'prix', 'masque'], ';');
    foreach ($pdo->query("SELECT id,sale_code,name,page_id,price,is_hidden FROM `{$t['items']}` ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $ids = cat_csv_ids((string)$r['page_id']);
        $noms = implode(' | ', array_map(fn($x) => $pages[$x] ?? ('#' . $x), $ids));
        fputcsv($fh, [(int)$r['id'], (string)$r['sale_code'], (string)$r['name'], (string)$r['page_id'], $noms, (int)$r['price'], (int)$r['is_hidden']], ';');
    }
    rewind($fh); $out = (string)stream_get_contents($fh); fclose($fh);
    return $out;
}

/** Liste des snapshots d'un environnement (sans le payload). */
function cat_snapshots_list(PDO $pdo, string $env, int $limit = 50): array {
    $st = $pdo->prepare("SELECT id,label,author_id,reason,created_at, CHAR_LENGTH(payload_json) AS taille
                         FROM cat_snapshots WHERE env=? ORDER BY id DESC LIMIT $limit");
    $st->execute([$env]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
