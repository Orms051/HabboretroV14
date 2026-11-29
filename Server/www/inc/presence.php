<?php
/**
 * HabboretroV14 — Présence « joueurs en ligne » (SOURCE UNIQUE).
 *
 * Lit EXCLUSIVEMENT la table `online_players`, alimentée par l'émulateur Kepler
 * (ajout à la connexion, retrait à la déconnexion, heartbeat de réconciliation
 * toutes les 60 s). Fenêtre de fraîcheur PRESENCE_WINDOW (180 s) : tolère 2–3
 * ticks manqués (coupure réseau) sans afficher de présence fantôme.
 *
 * Ce fichier est inclus par le SITE (v2) ET par l'ADMIN ; les deux définissent
 * chacun db(): PDO, donc les helpers appellent db() sans dépendre d'un
 * bootstrap précis. Garde-fou function_exists('db') : aucun fatal si inclus
 * dans un contexte dépourvu de db().
 *
 * Lecture seule — aucune écriture, aucune donnée joueur modifiée.
 * ⚠️ `users.figure` = le look ; `users.sex` ('M'/'F') = le sexe. Ne jamais
 * confondre avec d'hypothétiques colonnes `look`/`gender` (inexistantes ici).
 */

if (!defined('PRESENCE_WINDOW')) {
    define('PRESENCE_WINDOW', 180); // secondes de fraîcheur d'une présence
}

/**
 * Nombre de joueurs actuellement en ligne, dédupliqués par user_id.
 * Même filtre 180 s que presence_online_list() (critère unique).
 */
function presence_online_count(): int {
    if (!function_exists('db')) return 0;
    try {
        return (int) db()->query(
            'SELECT COUNT(DISTINCT user_id) FROM online_players'
            . ' WHERE updated_at >= UNIX_TIMESTAMP() - ' . PRESENCE_WINDOW
        )->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * Liste des joueurs en ligne, dédupliqués par user_id, joints à `users`.
 * Colonnes renvoyées : id, username, figure (le look), sex ('M'/'F'), rank,
 * since (début de présence, UNIX s), updated_at (dernière MAJ, UNIX s).
 * Même filtre 180 s que presence_online_count() (critère unique).
 *
 * @param int $limit 0 = tous ; sinon nombre maximum de joueurs.
 * @return array<int,array<string,mixed>>
 */
function presence_online_list(int $limit = 0): array {
    if (!function_exists('db')) return [];
    try {
        $sql = 'SELECT u.id, u.username, u.figure, u.sex, u.`rank`,'
             . ' MIN(op.since) AS since, MAX(op.updated_at) AS updated_at'
             . ' FROM online_players op'
             . ' JOIN users u ON u.id = op.user_id'
             . ' WHERE op.updated_at >= UNIX_TIMESTAMP() - ' . PRESENCE_WINDOW
             . ' GROUP BY u.id, u.username, u.figure, u.sex, u.`rank`'
             . ' ORDER BY since ASC, u.username ASC';
        if ($limit > 0) $sql .= ' LIMIT ' . (int) $limit;
        return db()->query($sql)->fetchAll();
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Libellé lisible de la durée de connexion, à partir de since (UNIX s).
 * Ex. « à l'instant », « depuis 12 min », « depuis 3 h 05 », « depuis 2 j ».
 */
function presence_duration_label(int $since): string {
    $s = time() - $since;
    if ($s < 60) return "à l'instant";
    $m = intdiv($s, 60);
    if ($m < 60) return 'depuis ' . $m . ' min';
    $h = intdiv($m, 60);
    $m = $m % 60;
    if ($h < 24) return 'depuis ' . $h . ' h' . ($m > 0 ? sprintf(' %02d', $m) : '');
    $j = intdiv($h, 24);
    return 'depuis ' . $j . ' j';
}
