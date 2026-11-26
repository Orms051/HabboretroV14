<?php
/* =====================================================================
 * admin/inc/catalogue2.php  —  « Catalogue (gestion) »  ÉTAPE 1
 * ---------------------------------------------------------------------
 * Édition RÉELLE du catalogue via BROUILLON -> PUBLICATION.
 *  - Toute modif est d'abord STAGÉE dans un brouillon (rien sur le LIVE).
 *  - La publication est atomique (verrou + snapshot auto_before_publish),
 *    refusée en cas de conflit, et suivie d'un rappel « :reload catalogue ».
 *  - Sauvegardes manuelles + restauration (non destructive / complète).
 * Le moteur (catalogue2_engine.php) est déjà requis par index.php.
 * ===================================================================== */
require_once __DIR__ . '/catalogue2_engine.php';

function page_catalogue2(): void {
    $pdo = db();
    $env = 'live';
    $adminId = (int)($_SESSION['admin']['id'] ?? 0);

    $draft = cat_draft_current($pdo, $adminId);
    $draftId = $draft ? (int)$draft['id'] : 0;
    $ops = $draftId ? cat_draft_ops($pdo, $draftId) : ['items' => [], 'pages' => []];
    $diff = $draftId ? cat_draft_diff($pdo, $draftId, $env) : ['items' => [], 'pages' => [], 'conflicts' => []];
    $nbStaged = count($ops['items']) + count($ops['pages']);

    // Pages id -> nom (résolution des catégories)
    $pages = [];
    foreach ($pdo->query('SELECT id,name,order_id,min_role,is_club_only,index_visible,image_headline,name_index,body FROM catalogue_pages ORDER BY order_id,id') as $r)
        $pages[(int)$r['id']] = $r;
    $catName = fn($pid) => isset($pages[(int)$pid]) ? h((string)$pages[(int)$pid]['name']) : '<span style="color:#c00">#' . h((string)$pid) . '</span>';
    $backList = '?p=catalogue2';

    page_title('🗂️ Catalogue — gestion',
        'Modifie en brouillon puis publie. Rien n\'est appliqué au catalogue en jeu tant que tu n\'as pas cliqué « Publier ».');

    /* =============================================================
     * ÉDITEUR D'ARTICLE  (?edititem=ID) -> stage dans le brouillon
     * ============================================================= */
    if (isset($_GET['edititem'])) {
        $st = $pdo->prepare('SELECT * FROM catalogue_items WHERE id=?'); $st->execute([(int)$_GET['edititem']]);
        $ei = $st->fetch();
        if ($ei) {
            $ids = array_filter(array_map('trim', explode(',', (string)$ei['page_id'])), fn($v) => $v !== '');
            $cats = $ids ? implode(', ', array_map($catName, $ids)) : '<span class="muted">—</span>';
            echo '<div class="panel"><div class="ph"><h3>' . furni_icon_img((string)$ei['sale_code'], 48) . ' ' . h((string)($ei['name'] !== '' ? $ei['name'] : $ei['sale_code'])) . '</h3><a class="lnk" href="' . $backList . '">← Retour</a></div>';
            echo '<form method="post" class="js" data-reload>' . csrf_field()
                . '<input type="hidden" name="action" value="cat2_stage_item"><input type="hidden" name="id" value="' . (int)$ei['id'] . '"><input type="hidden" name="back" value="' . h($backList) . '">';
            echo '<div class="row"><label style="flex:1">Nom<input name="name" value="' . h((string)$ei['name']) . '"></label>'
                . '<label>Prix (crédits)<input type="number" name="price" value="' . (int)$ei['price'] . '" style="width:110px"></label></div>';
            echo '<label style="margin-top:8px">Description<input name="description" value="' . h((string)$ei['description']) . '"></label>';
            echo '<label style="margin-top:8px">Catégories — <b>page_id</b> (ids séparés par des virgules, ex. <code>1,5</code>)<input name="page_id" value="' . h((string)$ei['page_id']) . '"></label>';
            echo '<p class="sm muted" style="margin:4px 0">Catégories actuelles : ' . $cats . '. Multi-catégories = plusieurs ids. (Le nom du meuble en salle se change dans « Meubles (défs) ».)</p>';
            echo '<label style="margin-top:4px;flex-direction:row;align-items:center"><input type="checkbox" name="is_hidden"' . ((int)$ei['is_hidden'] ? ' checked' : '') . '> Masqué au catalogue</label>';
            echo '<button style="margin-top:12px">🧩 Ajouter au brouillon</button>';
            echo ' <span class="sm muted">(non publié — tu valideras tout d\'un coup)</span></form>';
            echo '<p class="hint">sale_code : <code>' . h((string)$ei['sale_code']) . '</code></p></div>';
            return;
        }
    }

    /* =============================================================
     * ÉDITEUR DE CATÉGORIE  (?editpage=ID) -> stage dans le brouillon
     * ============================================================= */
    if (isset($_GET['editpage'])) {
        $ep = $pages[(int)$_GET['editpage']] ?? null;
        if ($ep) {
            echo '<div class="panel"><div class="ph"><h3>✏️ Catégorie : ' . h((string)$ep['name']) . ' (#' . (int)$ep['id'] . ')</h3><a class="lnk" href="' . $backList . '">← Retour</a></div>';
            echo '<form method="post" class="js" data-reload>' . csrf_field()
                . '<input type="hidden" name="action" value="cat2_stage_page"><input type="hidden" name="op" value="update"><input type="hidden" name="ref_id" value="' . (int)$ep['id'] . '"><input type="hidden" name="back" value="' . h($backList) . '">';
            echo '<div class="row"><label style="flex:1">Nom (onglet)<input name="name" value="' . h((string)$ep['name']) . '"></label>'
                . '<label>Ordre<input type="number" name="order_id" value="' . (int)$ep['order_id'] . '" style="width:90px"></label>'
                . '<label>Rang mini<input type="number" name="min_role" value="' . (int)$ep['min_role'] . '" style="width:90px"></label></div>';
            echo '<label style="margin-top:8px">Description (en-tête)<textarea name="body" rows="4">' . h((string)$ep['body']) . '</textarea></label>';
            echo '<div class="row" style="margin-top:8px"><label style="flex-direction:row;align-items:center"><input type="checkbox" name="index_visible"' . ((int)$ep['index_visible'] ? ' checked' : '') . '> Visible au catalogue</label>'
                . '<label style="flex-direction:row;align-items:center"><input type="checkbox" name="is_club_only"' . ((int)$ep['is_club_only'] ? ' checked' : '') . '> Réservé HC</label></div>';
            echo '<button style="margin-top:10px">🧩 Ajouter au brouillon</button></form></div>';
            return;
        }
    }

    /* =============================================================
     * NOUVELLE CATÉGORIE  (?newcat) -> stage create
     * ============================================================= */
    if (isset($_GET['newcat'])) {
        echo '<div class="panel"><div class="ph"><h3>➕ Nouvelle catégorie</h3><a class="lnk" href="' . $backList . '">← Retour</a></div>';
        echo '<form method="post" class="js" data-reload>' . csrf_field()
            . '<input type="hidden" name="action" value="cat2_stage_page"><input type="hidden" name="op" value="create"><input type="hidden" name="back" value="' . h($backList) . '">';
        echo '<div class="row"><label style="flex:1">Nom (onglet)<input name="name" required></label>'
            . '<label>Ordre<input type="number" name="order_id" value="0" style="width:90px"></label>'
            . '<label>Rang mini<input type="number" name="min_role" value="0" style="width:90px"></label></div>';
        echo '<label style="margin-top:8px">Description (en-tête)<textarea name="body" rows="3"></textarea></label>';
        echo '<div class="row" style="margin-top:8px"><label style="flex-direction:row;align-items:center"><input type="checkbox" name="index_visible" checked> Visible</label>'
            . '<label style="flex-direction:row;align-items:center"><input type="checkbox" name="is_club_only"> Réservé HC</label></div>';
        echo '<button style="margin-top:10px">🧩 Ajouter au brouillon</button>';
        echo '<p class="hint">La catégorie sera réellement créée (id attribué) à la publication.</p></form></div>';
        return;
    }

    /* =============================================================
     * RÉORGANISER LES CATÉGORIES  (?reorder=1) -> stage order_id
     * ============================================================= */
    if (isset($_GET['reorder'])) {
        echo '<div class="panel"><div class="ph"><h3>↕️ Réorganiser les catégories</h3><a class="lnk" href="' . $backList . '">← Retour</a></div>';
        echo '<p class="sm muted">Monte / descends les catégories, puis « Enregistrer l\'ordre dans le brouillon ». Rien n\'est appliqué avant la publication.</p>';
        echo '<form method="post" class="js" data-reload>' . csrf_field() . '<input type="hidden" name="action" value="cat2_reorder"><input type="hidden" name="back" value="?p=catalogue2&amp;reorder=1">';
        echo '<table class="clean"><thead><tr><th style="width:90px">Déplacer</th><th>#</th><th>Nom</th><th>Visible</th></tr></thead><tbody>';
        foreach ($pages as $pid => $pg) {
            echo '<tr><td style="white-space:nowrap">'
                . '<button type="button" class="mini ghost" title="Monter" onclick="var t=this.closest(\'tr\'),p=t.previousElementSibling;if(p)t.parentNode.insertBefore(t,p)">↑</button> '
                . '<button type="button" class="mini ghost" title="Descendre" onclick="var t=this.closest(\'tr\'),n=t.nextElementSibling;if(n)t.parentNode.insertBefore(n,t)">↓</button>'
                . '<input type="hidden" name="order[]" value="' . $pid . '"></td>'
                . '<td class="muted">' . $pid . '</td><td><b>' . h((string)$pg['name']) . '</b></td>'
                . '<td style="text-align:center">' . ((int)$pg['index_visible'] ? '✅' : '🚫') . '</td></tr>';
        }
        echo '</tbody></table><button style="margin-top:10px">🧩 Enregistrer l\'ordre dans le brouillon</button></form></div>';
        return;
    }

    /* =============================================================
     * OUTILS & DIAGNOSTIC  (?tools=1)
     * ============================================================= */
    if (isset($_GET['tools'])) {
        $diag = cat_diagnostics($pdo, $env);
        echo '<div class="panel"><div class="ph"><h3>🔎 Outils & diagnostic</h3><a class="lnk" href="' . $backList . '">← Retour</a></div>';

        $nbOrph = count($diag['orphans']); $nbEmptyP = count($diag['emptyPage']);
        echo '<h4 style="margin:6px 0">⚠️ Articles orphelins (' . $nbOrph . ') · sans catégorie (' . $nbEmptyP . ')</h4>';
        if ($nbOrph + $nbEmptyP > 0) {
            echo '<div class="row" style="gap:8px;align-items:flex-end;margin-bottom:8px">';
            if ($nbOrph) echo '<form method="post" class="js" data-reload data-confirm="Nettoyer les références de catégorie invalides des ' . $nbOrph . ' orphelins ?" style="margin:0">' . csrf_field() . '<input type="hidden" name="action" value="cat2_clean_orphans"><input type="hidden" name="back" value="?p=catalogue2&amp;tools=1"><button class="mini">🧹 Nettoyer les réfs invalides</button></form>';
            echo '<form method="post" class="js" data-reload data-confirm="Déplacer tous les orphelins/sans-catégorie vers la catégorie choisie ?" style="display:flex;gap:4px;align-items:center;margin:0">' . csrf_field() . '<input type="hidden" name="action" value="cat2_fix_orphans_move"><input type="hidden" name="back" value="?p=catalogue2&amp;tools=1"><span class="sm">Déplacer tout vers</span><select name="page_id">';
            foreach ($pages as $pid => $pgr) echo '<option value="' . $pid . '">' . h((string)$pgr['name']) . '</option>';
            echo '</select><button class="mini">📦 Déplacer</button></form></div>';
            echo '<table class="clean"><tr><th></th><th>Article</th><th>page_id</th><th>Catégorie(s) manquante(s)</th><th></th></tr>';
            foreach ($diag['orphans'] as $o) echo '<tr class="frow"><td>' . furni_icon_img((string)$o['sale_code']) . '</td><td><b>' . h((string)$o['name']) . '</b></td><td class="sm"><code>' . h((string)$o['page_id']) . '</code></td><td class="sm" style="color:#c00">' . h(implode(', ', $o['missing'])) . '</td><td><a class="mini ghost" href="?p=catalogue2&edititem=' . (int)$o['id'] . '">Éditer</a></td></tr>';
            foreach ($diag['emptyPage'] as $o) echo '<tr class="frow"><td>' . furni_icon_img((string)$o['sale_code']) . '</td><td><b>' . h((string)$o['name']) . '</b></td><td class="sm muted">(vide)</td><td class="sm muted">—</td><td><a class="mini ghost" href="?p=catalogue2&edititem=' . (int)$o['id'] . '">Éditer</a></td></tr>';
            echo '</table>';
        } else echo '<p class="muted sm">Aucun. 👍</p>';

        echo '<h4 style="margin:14px 0 6px">🔁 Doublons d\'articles — même article vendu en double (' . count($diag['dupMobis']) . ')</h4>';
        echo '<p class="sm muted" style="margin:0 0 6px">Un <b>vrai</b> doublon = le <b>même article vendable</b> (même <code>sale_code</code> + même variante) listé plusieurs fois. <i>Les variantes de couleur ne comptent PAS : elles ont un <code>sale_code</code> différent (ex. <code>divider_silo1*4</code> beige ≠ <code>*6</code> bleu) ou une variante différente (les 31 couleurs de papier peint). Un même meuble décliné en couleurs = normal.</i></p>';
        if ($diag['dupMobis']) {
            echo '<table class="clean"><tr><th>Article</th><th>sale_code</th><th>Exemplaires (id → catégorie)</th><th></th></tr>';
            foreach ($diag['dupMobis'] as $d) {
                $rows = implode('<br>', array_map(fn($a) => '<a class="mini ghost" href="?p=catalogue2&edititem=' . (int)$a['id'] . '">#' . (int)$a['id'] . '</a> → <span class="muted">' . h((string)$a['cats']) . '</span>', $d['articles']));
                $flag = $d['same_cat'] ? '<span style="color:#c00;font-weight:600">⚠️ même catégorie</span>' : '<span class="muted sm">catégories différentes</span>';
                echo '<tr class="frow"><td><b>' . h((string)$d['noms']) . '</b>' . ($d['special'] ? ' <span class="muted sm">var ' . (int)$d['special'] . '</span>' : '') . '</td>'
                    . '<td class="sm"><code>' . h((string)$d['sale_code']) . '</code></td><td class="sm">' . $rows . '</td><td class="sm">' . $flag . '</td></tr>';
            }
            echo '</table><p class="sm muted">« ⚠️ même catégorie » = vraiment en double au même endroit (à corriger). « catégories différentes » = peut être volontaire (vendu à 2 endroits). Pour dédoublonner : édition groupée « Retirer de la catégorie » ou mets l\'article en trop à <code>page_id</code> vide, ou masque-le.</p>';
        } else echo '<p class="muted sm">Aucun. 👍</p>';

        // MOBIS À RÉPARER (cube probable / sans définition / marqué manuellement)
        $broken = $diag['brokenMobis'];
        $nbAuto = 0; $nbManu = 0; foreach ($broken as $b) { if ($b['source'] === 'manuel') $nbManu++; else $nbAuto++; }
        echo '<h4 style="margin:14px 0 6px">🧊 Mobis à réparer (' . count($broken) . ') <span class="muted sm" style="font-weight:400">· ' . $nbAuto . ' auto · ' . $nbManu . ' marqués main</span></h4>';
        echo '<p class="sm muted" style="margin:0 0 6px">Détection <b>auto</b> = sprite sans <code>.cct</code> individuel dans <code>hof_furni</code> (ou sans définition). ⚠️ <b>Limite</b> : sur ton serveur <b>presque tous</b> les meubles ont un <code>.cct</code>, donc l\'auto en trouve peu — mais un meuble peut avoir son <code>.cct</code> et <b>quand même cuber</b> en jeu (classe manquante dans <code>hh_furni_classes.cct</code>, mauvaise révision…), ce qui n\'est <b>pas détectable automatiquement</b>. Dans ce cas, <b>marque-le à la main</b> ci-dessous quand tu le repères en jeu. Répare ensuite le sprite via <a class="lnk" href="?p=convert">🔧 Convertir furni</a>.</p>';
        // Marquage manuel d'un article
        echo '<form method="post" class="js" data-reload style="display:flex;gap:6px;align-items:flex-end;flex-wrap:wrap;margin:0 0 8px;padding:8px;border:1px dashed #cbd2e0;border-radius:8px">' . csrf_field() . '<input type="hidden" name="action" value="cat2_repair_flag"><input type="hidden" name="back" value="?p=catalogue2&amp;tools=1">';
        echo '<label class="sm">Marquer un article à réparer (id)<input name="item_id" type="number" placeholder="ex : 455" style="width:100px"></label>';
        echo '<label class="sm" style="flex:1;min-width:160px">Note (optionnel)<input name="note" placeholder="ex : cube en jeu malgré .cct"></label>';
        echo '<button class="mini">🔧 Marquer à réparer</button></form>';
        if ($broken) {
            echo '<form method="post" class="js" data-reload data-confirm="Masquer du catalogue les ' . count($broken) . ' mobi(s) à réparer ? (ajouté au brouillon, appliqué à la publication)" style="margin-bottom:8px">' . csrf_field() . '<input type="hidden" name="action" value="cat2_hide_broken"><input type="hidden" name="back" value="?p=catalogue2&amp;tools=1"><button class="mini">🙈 Masquer tous les mobis à réparer</button> <span class="sm muted">(le temps de les réparer)</span></form>';
            echo '<table class="clean"><tr><th></th><th>Article</th><th>Sprite</th><th>Problème</th><th>Source</th><th>Catégorie(s)</th><th>État</th><th></th></tr>';
            foreach ($broken as $b) {
                $src = $b['source'] === 'manuel' ? '<span style="color:#7a4ddb">✋ main</span>' : ($b['source'] === 'manuel+auto' ? '<span style="color:#7a4ddb">✋+auto</span>' : '<span class="muted">auto</span>');
                $unflag = (int)$b['definition_id'] > 0 && $b['source'] !== 'auto'
                    ? '<form method="post" class="js" data-reload style="display:inline" data-confirm="Retirer le marquage « à réparer » de ce meuble ?">' . csrf_field() . '<input type="hidden" name="action" value="cat2_repair_unflag"><input type="hidden" name="definition_id" value="' . (int)$b['definition_id'] . '"><input type="hidden" name="back" value="?p=catalogue2&amp;tools=1"><button class="mini ghost" title="Marquer réparé">✅</button></form> '
                    : '';
                echo '<tr class="frow"><td>' . furni_icon_img((string)$b['sale_code']) . '</td><td><b>' . h((string)$b['name']) . '</b> <span class="muted sm">#' . (int)$b['id'] . '</span></td>'
                    . '<td class="sm">' . ($b['sprite'] !== '' ? '<code>' . h((string)$b['sprite']) . '</code>' : '<span class="muted">—</span>') . '</td>'
                    . '<td class="sm" style="color:#c00">' . h((string)$b['reason']) . '</td>'
                    . '<td class="sm">' . $src . '</td>'
                    . '<td class="sm muted">' . h((string)$b['cats']) . '</td>'
                    . '<td style="text-align:center">' . ((int)$b['is_hidden'] ? '🙈 masqué' : '👁️ visible') . '</td>'
                    . '<td>' . $unflag . '<a class="mini ghost" href="?p=catalogue2&edititem=' . (int)$b['id'] . '">Éditer</a></td></tr>';
            }
            echo '</table>';
        } else echo '<p class="muted sm">Aucun en détection auto, et rien marqué à la main. 👍</p>';

        echo '<h4 style="margin:14px 0 6px">📭 Catégories vides (' . count($diag['emptyCats']) . ')</h4>';
        if ($diag['emptyCats']) {
            echo '<table class="clean"><tr><th>#</th><th>Nom</th><th></th></tr>';
            foreach ($diag['emptyCats'] as $c) {
                $delC = 'Supprimer définitivement la catégorie « ' . (string)$c['name'] . ' » (#' . (int)$c['id'] . ') ? Elle est vide. La suppression ne sera appliquée qu\'à la publication (sauvegarde auto avant).';
                echo '<tr class="frow"><td class="muted">' . (int)$c['id'] . '</td><td><b>' . h((string)$c['name']) . '</b></td><td><form method="post" class="js" data-reload style="display:inline">' . csrf_field() . '<input type="hidden" name="action" value="cat2_cat_vis"><input type="hidden" name="ref_id" value="' . (int)$c['id'] . '"><input type="hidden" name="vis" value="0"><input type="hidden" name="back" value="?p=catalogue2&amp;tools=1"><button class="mini ghost">Masquer</button></form> '
                    . '<form method="post" class="js" data-reload data-confirm="' . h($delC) . '" style="display:inline">' . csrf_field() . '<input type="hidden" name="action" value="cat2_delete_cat"><input type="hidden" name="ref_id" value="' . (int)$c['id'] . '"><input type="hidden" name="back" value="?p=catalogue2&amp;tools=1"><button class="mini ghost" style="color:#c00">🗑️ Supprimer</button></form> '
                    . '<a class="mini ghost" href="?p=catalogue2&editpage=' . (int)$c['id'] . '">Éditer</a></td></tr>';
            }
            echo '</table>';
        } else echo '<p class="muted sm">Aucune. 👍</p>';

        echo '<h4 style="margin:14px 0 6px">🧭 Catégories en double — même name_index (' . count($diag['dupCats']) . ')</h4>';
        if ($diag['dupCats']) {
            echo '<table class="clean"><tr><th>name_index</th><th>Ids</th></tr>';
            foreach ($diag['dupCats'] as $d) { $links = implode(' ', array_map(fn($id) => '<a class="mini ghost" href="?p=catalogue2&editpage=' . $id . '">#' . $id . '</a>', $d['ids'])); echo '<tr class="frow"><td class="sm"><code>' . h((string)$d['name_index']) . '</code></td><td>' . $links . '</td></tr>'; }
            echo '</table>';
        } else echo '<p class="muted sm">Aucune. 👍</p>';

        echo '<p class="hint" style="margin-top:10px">Toutes les corrections passent par le brouillon — rien n\'est appliqué avant la publication.</p></div>';
        return;
    }

    /* =============================================================
     * FUSIONNER DEUX CATÉGORIES  (?merge=1)
     * ============================================================= */
    if (isset($_GET['merge'])) {
        echo '<div class="panel"><div class="ph"><h3>🔗 Fusionner deux catégories</h3><a class="lnk" href="' . $backList . '">← Retour</a></div>';
        echo '<p class="sm muted">Verse tout le contenu de la catégorie <b>source</b> dans la <b>cible</b> : chaque article reçoit la cible et perd la source (ses autres catégories sont conservées). La source devient vide (et masquée si coché). Elle n\'est pas supprimée.</p>';
        echo '<form method="post" class="js" data-reload data-confirm="Préparer la fusion dans le brouillon ?">' . csrf_field() . '<input type="hidden" name="action" value="cat2_merge_cat"><input type="hidden" name="back" value="?p=catalogue2&amp;merge=1">';
        echo '<div class="row" style="gap:10px;align-items:flex-end;flex-wrap:wrap">';
        echo '<label>Source (vidée)<select name="from">';
        foreach ($pages as $pid => $pgr) echo '<option value="' . $pid . '">' . h((string)$pgr['name']) . ' (#' . $pid . ')</option>';
        echo '</select></label>';
        echo '<label>Cible<select name="to">';
        foreach ($pages as $pid => $pgr) echo '<option value="' . $pid . '">' . h((string)$pgr['name']) . ' (#' . $pid . ')</option>';
        echo '</select></label>';
        echo '<label style="flex-direction:row;align-items:center"><input type="checkbox" name="hide" checked> Masquer la source</label>';
        echo '<button class="mini">🔗 Préparer la fusion</button></div></form>';
        echo '<p class="hint">Rien n\'est appliqué avant la publication.</p></div>';
        return;
    }

    /* =============================================================
     * GRILLE VISUELLE (vignettes)  (?grid=1) — sélection + actions groupées
     * Lecture seule côté affichage ; les actions réutilisent cat2_bulk (déjà testé).
     * ============================================================= */
    if (isset($_GET['grid'])) {
        $gq = trim($_GET['q'] ?? '');
        $gcat = (int)($_GET['cat'] ?? 0);
        $gvis = in_array(($_GET['vis'] ?? 'all'), ['all', 'shown', 'hidden'], true) ? ($_GET['vis'] ?? 'all') : 'all';
        $pgN = cur_page(); $off = ($pgN - 1) * PER_PAGE;
        [$where, $params] = cat_item_filter($env, ['q' => $gq, 'cat' => $gcat, 'vis' => $gvis]);
        $cc = $pdo->prepare("SELECT COUNT(*) FROM catalogue_items $where"); $cc->execute($params); $gtotal = (int)$cc->fetchColumn();
        $ls = $pdo->prepare("SELECT id,sale_code,name,page_id,price,is_hidden FROM catalogue_items $where ORDER BY id LIMIT " . PER_PAGE . " OFFSET " . $off); $ls->execute($params);
        $gitems = $ls->fetchAll(PDO::FETCH_ASSOC);
        $gbase = '?p=catalogue2&grid=1' . ($gq !== '' ? '&q=' . urlencode($gq) : '') . ($gcat ? '&cat=' . $gcat : '') . ($gvis !== 'all' ? '&vis=' . $gvis : '');

        echo '<div class="panel"><div class="ph"><h3>🖼️ Grille visuelle — ' . $gtotal . '</h3><a class="lnk" href="' . $backList . '">← Retour</a></div>';
        echo '<form method="get" class="srch" style="gap:6px;flex-wrap:wrap"><input type="hidden" name="p" value="catalogue2"><input type="hidden" name="grid" value="1">';
        echo '<input name="q" value="' . h($gq) . '" placeholder="🔍 Rechercher...">';
        echo '<select name="cat"><option value="0">Toutes catégories</option>';
        foreach ($pages as $pid => $pgr) echo '<option value="' . $pid . '"' . ($gcat === $pid ? ' selected' : '') . '>' . h((string)$pgr['name']) . '</option>';
        echo '</select>';
        echo '<select name="vis"><option value="all"' . ($gvis === 'all' ? ' selected' : '') . '>Tous</option><option value="shown"' . ($gvis === 'shown' ? ' selected' : '') . '>Visibles</option><option value="hidden"' . ($gvis === 'hidden' ? ' selected' : '') . '>Masqués</option></select>';
        echo '<button class="mini">Filtrer</button></form>';

        // Barre d'actions groupées (réutilise l'action testée cat2_bulk)
        echo '<form method="post" class="js" data-reload data-confirm="Ajouter cette action groupée au brouillon ?">' . csrf_field();
        echo '<input type="hidden" name="action" value="cat2_bulk"><input type="hidden" name="back" value="' . h($gbase) . '">';
        echo '<input type="hidden" name="q" value="' . h($gq) . '"><input type="hidden" name="cat" value="' . $gcat . '"><input type="hidden" name="vis" value="' . h($gvis) . '">';
        echo '<div style="border:1px solid #e2e6ee;border-radius:8px;padding:10px;margin-bottom:10px;display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end">';
        echo '<label style="flex-direction:row;align-items:center;gap:4px"><input type="checkbox" onclick="for(const c of this.closest(\'form\').querySelectorAll(\'.selbox\'))c.checked=this.checked"> Tout cocher</label>';
        echo '<label>Portée<select name="scope"><option value="checked">Articles cochés</option><option value="filter">Tout le filtre (' . $gtotal . ')</option></select></label>';
        echo '<label>Action<select name="bulkop">'
            . '<option value="cat_add">Ajouter à la catégorie</option>'
            . '<option value="cat_remove">Retirer de la catégorie</option>'
            . '<option value="cat_set">Déplacer vers (remplace)</option>'
            . '<option value="price_set">Fixer le prix à…</option>'
            . '<option value="price_mult">Multiplier le prix par…</option>'
            . '<option value="hide">Masquer</option>'
            . '<option value="show">Rendre visible</option>'
            . '</select></label>';
        echo '<label>Catégorie cible<select name="page_id">';
        foreach ($pages as $pid => $pgr) echo '<option value="' . $pid . '">' . h((string)$pgr['name']) . '</option>';
        echo '</select></label>';
        echo '<label>Valeur<input name="value" value="1" style="width:90px"></label>';
        echo '<button class="mini">🧩 Ajouter au brouillon</button></div>';

        echo '<div style="display:flex;flex-wrap:wrap;gap:10px">';
        foreach ($gitems as $it) {
            $ids = array_filter(array_map('trim', explode(',', (string)$it['page_id'])), fn($v) => $v !== '');
            $cats = $ids ? implode(', ', array_map($catName, $ids)) : '<span class="muted">—</span>';
            $label = (string)$it['name'] !== '' ? h((string)$it['name']) : '<span class="muted">(' . h((string)$it['sale_code']) . ')</span>';
            echo '<div style="width:122px;border:1px solid #e2e6ee;border-radius:8px;padding:8px;text-align:center;position:relative">'
                . '<input type="checkbox" class="selbox" name="sel[]" value="' . (int)$it['id'] . '" style="position:absolute;top:6px;left:6px">'
                . ((int)$it['is_hidden'] ? '<span style="position:absolute;top:6px;right:6px" title="Masqué">🚫</span>' : '')
                . '<div style="height:52px;display:flex;align-items:center;justify-content:center">' . furni_icon_img((string)$it['sale_code'], 48) . '</div>'
                . '<div class="sm" style="font-weight:600;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="' . h((string)$it['name']) . '">' . $label . '</div>'
                . '<div class="sm muted" style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap">' . $cats . '</div>'
                . '<div class="sm">' . (int)$it['price'] . ' cr</div>'
                . '<a class="mini ghost" href="' . h($gbase) . '&edititem=' . (int)$it['id'] . '">Éditer</a>'
                . '</div>';
        }
        echo '</div>';
        if (!$gitems) echo '<p class="muted sm">Aucun article pour ce filtre.</p>';
        echo '</form>'; pager($gtotal, $pgN, $gbase); echo '</div>';
        return;
    }

    /* =============================================================
     * PANNEAU BROUILLON
     * ============================================================= */
    echo '<div class="panel" style="border-left:4px solid ' . ($nbStaged ? '#e0a800' : '#3a7afe') . '">';
    echo '<div class="ph"><h3>📝 Brouillon</h3>';
    if (!$draftId) {
        echo '<form method="post" class="js" data-reload style="margin:0">' . csrf_field() . '<input type="hidden" name="action" value="cat2_draft_new"><input type="hidden" name="back" value="' . h($backList) . '"><button class="mini">Ouvrir un brouillon</button></form>';
    }
    echo '</div>';
    if (!$draftId) {
        echo '<p class="muted sm" style="margin:0">Aucun brouillon ouvert. Édite un article ou une catégorie (ci-dessous) : un brouillon s\'ouvrira automatiquement. Rien n\'est publié tant que tu ne cliques pas « Publier ».</p>';
    } else {
        echo '<p class="sm muted">« ' . h((string)$draft['label']) . " » · $nbStaged modif(s) en attente · maj " . h((string)$draft['updated_at']) . '</p>';

        if (!empty($diff['conflicts'])) {
            echo '<div style="border:1px solid #e0a800;background:#fff8e6;border-radius:8px;padding:10px;margin-bottom:10px"><b>⚠️ Conflits (le LIVE a changé depuis la mise en brouillon)</b><ul class="sm" style="margin:6px 0 0">';
            foreach ($diff['conflicts'] as $c) echo '<li>' . h(($c['kind'] ?? '') . ' #' . ($c['id'] ?? '?') . ' : ' . ($c['reason'] ?? '')) . '</li>';
            echo '</ul><p class="sm" style="margin:6px 0 0">La publication sera refusée tant que ces conflits ne sont pas levés (retire la modif concernée ou rouvre-la à partir des valeurs actuelles).</p></div>';
        }

        // Articles en attente
        if ($ops['items']) {
            echo '<table class="clean"><tr><th>Article</th><th>Modifications</th><th></th></tr>';
            foreach ($ops['items'] as $op) {
                $iid = (int)$op['item_id'];
                $live = $pdo->prepare('SELECT sale_code,name,page_id,price,is_hidden,description FROM catalogue_items WHERE id=?'); $live->execute([$iid]); $live = $live->fetch() ?: [];
                $chips = [];
                $cmp = ['new_name' => ['Nom', 'name'], 'new_description' => ['Desc', 'description'], 'new_page_id' => ['Catégories', 'page_id'], 'new_order_id' => ['Ordre', 'order_id'], 'new_price' => ['Prix', 'price'], 'new_is_hidden' => ['Masqué', 'is_hidden']];
                foreach ($cmp as $nf => $info) {
                    if ($op[$nf] === null) continue;
                    $old = (string)($live[$info[1]] ?? '');
                    if ((string)$op[$nf] === $old) continue;
                    $av = $nf === 'new_page_id' ? implode(',', array_map('strval', array_filter(array_map('trim', explode(',', $old)), fn($v) => $v !== ''))) : $old;
                    $ap = (string)$op[$nf];
                    $chips[] = '<span class="sm">' . h($info[0]) . ' : <span class="muted">' . h($av) . '</span> → <b>' . h($ap) . '</b></span>';
                }
                echo '<tr class="frow"><td>' . furni_icon_img((string)($live['sale_code'] ?? '')) . ' <b>' . h((string)($live['name'] ?? ('#' . $iid))) . '</b></td>'
                    . '<td>' . ($chips ? implode('<br>', $chips) : '<span class="muted sm">(aucun changement effectif)</span>') . '</td>'
                    . '<td><a class="mini ghost" href="?p=catalogue2&edititem=' . $iid . '">Revoir</a> '
                    . '<form method="post" class="js" data-reload style="display:inline">' . csrf_field() . '<input type="hidden" name="action" value="cat2_unstage_item"><input type="hidden" name="id" value="' . $iid . '"><input type="hidden" name="back" value="' . h($backList) . '"><button class="mini ghost" title="Retirer">➖</button></form></td></tr>';
            }
            echo '</table>';
        }
        // Catégories en attente
        if ($ops['pages']) {
            echo '<table class="clean" style="margin-top:8px"><tr><th>Catégorie</th><th>Opération</th><th></th></tr>';
            foreach ($ops['pages'] as $op) {
                if ($op['op'] === 'create') {
                    $desc = 'CRÉER « <b>' . h((string)$op['name']) . '</b> » (ordre ' . (int)$op['order_id'] . ')';
                    $who = '<span class="sm muted">nouvelle</span>';
                } elseif ($op['op'] === 'delete') {
                    $who = '<b>' . $catName((int)$op['ref_id']) . '</b> <span class="muted">#' . (int)$op['ref_id'] . '</span>';
                    $desc = '<span style="color:#c00">🗑️ SUPPRIMER cette catégorie (vide)</span>';
                } else {
                    $who = '<b>' . $catName((int)$op['ref_id']) . '</b> <span class="muted">#' . (int)$op['ref_id'] . '</span>';
                    $parts = [];
                    foreach (['name' => 'Nom', 'order_id' => 'Ordre', 'min_role' => 'Rang', 'index_visible' => 'Visible', 'is_club_only' => 'HC', 'image_headline' => 'En-tête', 'body' => 'Desc'] as $c => $lbl)
                        if ($op[$c] !== null) $parts[] = $lbl . '=' . h((string)$op[$c]);
                    $desc = 'MAJ : ' . ($parts ? implode(', ', $parts) : '—');
                }
                echo '<tr class="frow"><td>' . $who . '</td><td class="sm">' . $desc . '</td>'
                    . '<td><form method="post" class="js" data-reload style="display:inline">' . csrf_field() . '<input type="hidden" name="action" value="cat2_unstage_page"><input type="hidden" name="id" value="' . (int)$op['id'] . '"><input type="hidden" name="back" value="' . h($backList) . '"><button class="mini ghost" title="Retirer">➖</button></form></td></tr>';
            }
            echo '</table>';
        }
        if (!$nbStaged) echo '<p class="muted sm">Brouillon vide. Édite un article/une catégorie ci-dessous.</p>';

        // Actions brouillon
        echo '<div class="row" style="margin-top:12px;gap:8px">';
        $pubConfirm = 'Publier le brouillon sur le catalogue EN JEU ? Une sauvegarde automatique sera créée avant.';
        echo '<form method="post" class="js" data-reload data-confirm="' . h($pubConfirm) . '" style="margin:0">' . csrf_field() . '<input type="hidden" name="action" value="cat2_publish"><input type="hidden" name="draft_id" value="' . $draftId . '"><input type="hidden" name="back" value="' . h($backList) . '"><button' . ($nbStaged ? '' : ' disabled') . '>🚀 Publier</button></form>';
        echo '<form method="post" class="js" data-reload data-confirm="Jeter ce brouillon et toutes ses modifs en attente ?" style="margin:0">' . csrf_field() . '<input type="hidden" name="action" value="cat2_draft_discard"><input type="hidden" name="draft_id" value="' . $draftId . '"><input type="hidden" name="back" value="' . h($backList) . '"><button class="mini ghost">🗑️ Jeter</button></form>';
        echo '</div>';
        echo '<p class="hint" style="margin-top:8px">Après publication, lance <code>:reload catalogue</code> en jeu (aucun redémarrage requis).</p>';
    }
    echo '</div>';

    /* =============================================================
     * SAUVEGARDES / RESTAURATION
     * ============================================================= */
    echo '<details class="panel"><summary><b>💾 Sauvegardes & restauration</b></summary>';
    echo '<p class="sm muted">Chaque publication crée une sauvegarde auto. Tu peux aussi en créer une à la demande et restaurer un état antérieur.</p>';
    echo '<div class="row" style="gap:8px;margin-bottom:10px;align-items:center;flex-wrap:wrap">';
    echo '<form method="post" class="js" data-reload style="margin:0">' . csrf_field() . '<input type="hidden" name="action" value="cat2_snapshot"><input type="hidden" name="back" value="' . h($backList) . '"><button class="mini">💾 Créer une sauvegarde maintenant</button></form>';
    echo '<a class="mini ghost" href="?p=catalogue2&export=json" title="Télécharge tout le catalogue (pages + articles + packs) en JSON">⬇️ Exporter (JSON complet)</a>';
    echo '<a class="mini ghost" href="?p=catalogue2&export=csv" title="Télécharge les articles en CSV (tableur)">⬇️ Exporter les articles (CSV)</a>';
    echo '</div>';
    $snaps = cat_snapshots_list($pdo, $env, 40);
    if ($snaps) {
        echo '<table class="clean"><tr><th>#</th><th>Quand</th><th>Type</th><th>Libellé</th><th>Restaurer</th></tr>';
        $rlabel = ['auto_before_publish' => 'avant publication', 'auto_before_restore' => 'avant restauration', 'manual' => 'manuelle'];
        foreach ($snaps as $s) {
            $rc = 'Restaurer la sauvegarde #' . (int)$s['id'] . ' ? (mode « complet » = supprime aussi ce qui a été créé après). Une sauvegarde de sécurité sera prise avant.';
            echo '<tr class="frow"><td class="muted">' . (int)$s['id'] . '</td><td class="sm">' . h((string)$s['created_at']) . '</td>'
                . '<td class="sm">' . h($rlabel[$s['reason']] ?? (string)$s['reason']) . '</td>'
                . '<td class="sm">' . h((string)($s['label'] ?? '')) . '</td>'
                . '<td><form method="post" class="js" data-reload data-confirm="' . h($rc) . '" style="display:flex;gap:4px;align-items:center;margin:0">' . csrf_field()
                . '<input type="hidden" name="action" value="cat2_restore"><input type="hidden" name="id" value="' . (int)$s['id'] . '"><input type="hidden" name="back" value="' . h($backList) . '">'
                . '<select name="mode" class="mini"><option value="non_destructif">non destructif</option><option value="complet">complet</option></select>'
                . '<button class="mini ghost">♻️</button></form></td></tr>';
        }
        echo '</table>';
    } else echo '<p class="muted sm">Aucune sauvegarde pour le moment.</p>';
    echo '</details>';

    /* =============================================================
     * STATISTIQUES (lecture)
     * ============================================================= */
    $totalItems = (int)$pdo->query('SELECT COUNT(*) FROM catalogue_items')->fetchColumn();
    $nbPackages = (int)$pdo->query('SELECT COUNT(*) FROM catalogue_packages')->fetchColumn();
    $nbHidden = (int)$pdo->query('SELECT COUNT(*) FROM catalogue_items WHERE is_hidden=1')->fetchColumn();
    $nbMulti = (int)$pdo->query("SELECT COUNT(*) FROM catalogue_items WHERE page_id LIKE '%,%'")->fetchColumn();
    $tiles = [['📄', count($pages), 'Catégories'], ['🪑', $totalItems, 'Articles'], ['📦', $nbPackages, 'Packs'], ['🚫', $nbHidden, 'Masqués'], ['🔗', $nbMulti, 'Multi-catégories']];
    echo '<div class="panel"><div class="ph"><h3>📊 Catalogue</h3><span><a class="mini ghost" href="?p=catalogue2&grid=1">🖼️ Grille</a> <a class="mini ghost" href="?p=catalogue2&tools=1">🔎 Outils</a> <a class="mini ghost" href="?p=catalogue2&merge=1">🔗 Fusionner</a> <a class="mini ghost" href="?p=catalogue2&reorder=1">↕️ Réorganiser</a> <a class="mini ghost" href="?p=catalogue2&newcat=1">➕ Nouvelle catégorie</a></span></div><div style="display:flex;flex-wrap:wrap;gap:10px">';
    foreach ($tiles as $t) echo '<div style="flex:1;min-width:110px;border:1px solid #e2e6ee;border-radius:8px;padding:10px;text-align:center"><div style="font-size:21px;font-weight:700">' . $t[0] . ' ' . (int)$t[1] . '</div><div class="sm muted">' . h($t[2]) . '</div></div>';
    echo '</div></div>';

    /* =============================================================
     * CATÉGORIES (liste + éditer)
     * ============================================================= */
    echo '<details class="panel"><summary><b>📄 Catégories (' . count($pages) . ')</b></summary>';
    echo '<input class="filt" style="margin:8px 0;min-width:220px" oninput="filt(this,\'c2pg\')" placeholder="🔍 Filtrer...">';
    echo '<table class="clean" id="c2pg"><tr><th>Ordre</th><th>#</th><th>Nom</th><th>Rang</th><th>Club</th><th>Visible</th><th></th></tr>';
    foreach ($pages as $pid => $pg) {
        echo '<tr class="frow"><td class="sm muted"><b>' . (int)$pg['order_id'] . '</b></td><td class="muted">' . $pid . '</td>'
            . '<td><b>' . h((string)$pg['name']) . '</b></td><td class="sm">' . (int)$pg['min_role'] . '</td>'
            . '<td style="text-align:center">' . ((int)$pg['is_club_only'] ? '⭐' : '') . '</td>'
            . '<td style="text-align:center">' . ((int)$pg['index_visible'] ? '✅' : '🚫') . '</td>'
            . '<td><a class="mini ghost" href="?p=catalogue2&editpage=' . $pid . '">Éditer</a></td></tr>';
    }
    echo '</table></details>';

    /* =============================================================
     * ARTICLES (filtres + multi-sélection + édition groupée)
     * ============================================================= */
    $q = trim($_GET['q'] ?? '');
    $catF = (int)($_GET['cat'] ?? 0);
    $visF = in_array(($_GET['vis'] ?? 'all'), ['all', 'shown', 'hidden'], true) ? ($_GET['vis'] ?? 'all') : 'all';
    $pgN = cur_page(); $off = ($pgN - 1) * PER_PAGE;
    $filter = ['q' => $q, 'cat' => $catF, 'vis' => $visF];
    [$where, $params] = cat_item_filter($env, $filter);
    $cc = $pdo->prepare("SELECT COUNT(*) FROM catalogue_items $where"); $cc->execute($params); $total = (int)$cc->fetchColumn();
    $ls = $pdo->prepare("SELECT id,sale_code,name,description,page_id,order_id,price,is_hidden FROM catalogue_items $where ORDER BY id LIMIT " . PER_PAGE . " OFFSET " . $off); $ls->execute($params);
    $items = $ls->fetchAll(PDO::FETCH_ASSOC);
    $base = '?p=catalogue2' . ($q !== '' ? '&q=' . urlencode($q) : '') . ($catF ? '&cat=' . $catF : '') . ($visF !== 'all' ? '&vis=' . $visF : '');

    echo '<div class="panel"><div class="ph"><h3>🪑 Articles — ' . $total . '</h3>';
    echo '<form method="get" class="srch" style="gap:6px;flex-wrap:wrap"><input type="hidden" name="p" value="catalogue2">';
    echo '<input name="q" value="' . h($q) . '" placeholder="🔍 Rechercher...">';
    echo '<select name="cat"><option value="0">Toutes catégories</option>';
    foreach ($pages as $pid => $pgr) echo '<option value="' . $pid . '"' . ($catF === $pid ? ' selected' : '') . '>' . h((string)$pgr['name']) . '</option>';
    echo '</select>';
    echo '<select name="vis"><option value="all"' . ($visF === 'all' ? ' selected' : '') . '>Tous</option><option value="shown"' . ($visF === 'shown' ? ' selected' : '') . '>Visibles</option><option value="hidden"' . ($visF === 'hidden' ? ' selected' : '') . '>Masqués</option></select>';
    echo '<button class="mini">Filtrer</button></form></div>';

    // Barre d'édition groupée (enveloppe le tableau de cases à cocher)
    echo '<form method="post" class="js" data-reload data-confirm="Ajouter cette action groupée au brouillon ?">' . csrf_field();
    echo '<input type="hidden" name="action" value="cat2_bulk"><input type="hidden" name="back" value="' . h($base) . '">';
    echo '<input type="hidden" name="q" value="' . h($q) . '"><input type="hidden" name="cat" value="' . $catF . '"><input type="hidden" name="vis" value="' . h($visF) . '">';
    echo '<div style="border:1px solid #e2e6ee;border-radius:8px;padding:10px;margin-bottom:8px;display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end">';
    echo '<label>Portée<select name="scope"><option value="checked">Articles cochés</option><option value="filter">Tout le filtre (' . $total . ')</option></select></label>';
    echo '<label>Action<select name="bulkop">'
        . '<option value="cat_add">Ajouter à la catégorie</option>'
        . '<option value="cat_remove">Retirer de la catégorie</option>'
        . '<option value="cat_set">Déplacer vers (remplace)</option>'
        . '<option value="price_set">Fixer le prix à…</option>'
        . '<option value="price_mult">Multiplier le prix par…</option>'
        . '<option value="hide">Masquer</option>'
        . '<option value="show">Rendre visible</option>'
        . '</select></label>';
    echo '<label>Catégorie cible<select name="page_id">';
    foreach ($pages as $pid => $pgr) echo '<option value="' . $pid . '">' . h((string)$pgr['name']) . '</option>';
    echo '</select></label>';
    echo '<label>Valeur<input name="value" value="1" style="width:90px"></label>';
    echo '<button class="mini">🧩 Ajouter au brouillon</button>';
    echo '</div>';
    echo '<p class="sm muted" style="margin:0 0 6px">« Ajouter/Retirer/Déplacer » utilisent la <b>catégorie cible</b> (les autres associations sont préservées pour Ajouter/Retirer). « Prix » utilisent la <b>valeur</b> (ex. 0.5 = −50 %). Rien n\'est appliqué avant la publication.</p>';

    echo '<table class="clean"><tr><th><input type="checkbox" title="Tout cocher" onclick="for(const c of this.closest(\'form\').querySelectorAll(\'.selbox\'))c.checked=this.checked"></th><th></th><th>Nom</th><th>Catégorie(s)</th><th>Prix</th><th>Vis.</th><th></th></tr>';
    foreach ($items as $it) {
        $label = (string)$it['name'] !== '' ? h((string)$it['name']) : '<span class="muted">(' . h((string)$it['sale_code']) . ')</span>';
        $ids = array_filter(array_map('trim', explode(',', (string)$it['page_id'])), fn($v) => $v !== '');
        $cats = $ids ? implode(', ', array_map($catName, $ids)) : '<span class="muted">—</span>';
        echo '<tr class="frow"><td><input type="checkbox" class="selbox" name="sel[]" value="' . (int)$it['id'] . '"></td>'
            . '<td>' . furni_icon_img((string)$it['sale_code']) . '</td><td><b>' . $label . '</b></td>'
            . '<td class="sm muted">' . $cats . '</td><td class="sm" style="white-space:nowrap">' . (int)$it['price'] . ' cr</td>'
            . '<td style="text-align:center">' . ((int)$it['is_hidden'] ? '🚫' : '✅') . '</td>'
            . '<td><a class="mini ghost" href="' . h($base) . '&edititem=' . (int)$it['id'] . '">Éditer</a></td></tr>';
    }
    echo '</table></form>'; pager($total, $pgN, $base); echo '</div>';
}

page_catalogue2();
