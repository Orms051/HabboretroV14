package org.alexdev.kepler.dao.mysql;

import org.alexdev.kepler.dao.Storage;
import org.alexdev.kepler.game.player.Player;
import org.alexdev.kepler.game.player.PlayerManager;
import org.alexdev.kepler.util.config.ServerConfiguration;
import org.slf4j.Logger;
import org.slf4j.LoggerFactory;

import java.sql.Connection;
import java.sql.PreparedStatement;
import java.sql.ResultSet;
import java.util.HashSet;
import java.util.Set;
import java.util.regex.Pattern;

/**
 * Présence réelle des joueurs connectés (étape 2 du chantier « joueurs en ligne »).
 *
 * <p>Écrit en temps réel la table {@code online_players}, source UNIQUE et fiable
 * lue par le PHP (bouton admin « En ligne », page Communauté, compteur accueil),
 * à la place de l'heuristique non fiable sur {@code users.last_online}.</p>
 *
 * <p>Cycle d'écriture :</p>
 * <ul>
 *   <li>INSERT (UPSERT) à la connexion — {@link #add(int)} depuis {@code Player.login()} ;</li>
 *   <li>DELETE à la déconnexion — {@link #remove(int)} depuis {@code Player.dispose()} ;</li>
 *   <li>purge ciblée au démarrage — {@link #init()} (WHERE instance_id=?) ;</li>
 *   <li>réconciliation toutes les 60 s — {@link #heartbeatTick()} : UPSERT des présents
 *       (préserve {@code since}, rafraîchit {@code updated_at}) + DELETE des absents.</li>
 * </ul>
 *
 * <p><b>Isolation multi-instance</b> : chaque écriture est bornée à {@code instance_id}
 * (config {@code instance.id}). Une instance ne touche JAMAIS les présences d'une autre.</p>
 *
 * <p><b>Fail-safe</b> : si {@code instance.id} est absent/invalide, la fonctionnalité est
 * DÉSACTIVÉE (log explicite) et toutes les méthodes deviennent des no-op — le jeu continue
 * normalement. Toute erreur SQL est journalisée sans jamais interrompre connexion/déconnexion
 * (perte MariaDB transitoire non bloquante).</p>
 */
public class OnlinePlayerDao {

    private static final Logger log = LoggerFactory.getLogger(OnlinePlayerDao.class);

    /** 1-32 caractères, alphanumérique + point/tiret/underscore. Pas de troncature silencieuse. */
    private static final Pattern INSTANCE_ID_PATTERN = Pattern.compile("^[A-Za-z0-9._-]{1,32}$");

    /** Fenêtre (secondes) en dessous de laquelle une présence est considérée « récente ». */
    private static final long RECENT_WINDOW_SECONDS = 180L;

    /** Résolu une seule fois au démarrage. Null tant que {@link #init()} n'a pas validé l'id. */
    private static volatile String instanceId = null;

    /** Fonctionnalité active uniquement si l'instance.id est valide ET la table prête. */
    private static volatile boolean enabled = false;

    private OnlinePlayerDao() {
    }

    private static long now() {
        return System.currentTimeMillis() / 1000L;
    }

    /**
     * Résout et valide {@code instance.id}, crée la table au besoin, avertit si des présences
     * récentes existent déjà sous cet id, puis purge les présences de CETTE instance.
     *
     * <p>À appeler une seule fois au démarrage, après {@code Storage.connect()}.</p>
     */
    public static void init() {
        String raw = ServerConfiguration.getStringOrDefault("instance.id", "");
        String id = (raw == null) ? "" : raw.trim();

        if (!INSTANCE_ID_PATTERN.matcher(id).matches()) {
            enabled = false;
            instanceId = null;
            log.error("[online_players] instance.id absent ou invalide (valeur = '{}') — "
                    + "présence en ligne DÉSACTIVÉE. Renseigne instance.id (1-32 car. parmi "
                    + "[A-Za-z0-9._-], ex. « live ») dans server.ini puis redémarre.", id);
            return;
        }

        instanceId = id;

        if (!ensureTable()) {
            enabled = false;
            log.error("[online_players] table indisponible — présence en ligne DÉSACTIVÉE "
                    + "(instance.id='{}'). Joue la migration 2026-11-29_online_players.sql.", instanceId);
            return;
        }

        warnIfInstanceAlreadyLive();
        int purged = clearInstance();

        enabled = true;
        log.info("[online_players] présence en ligne ACTIVÉE (instance.id='{}', {} présence(s) "
                + "résiduelle(s) purgée(s) au démarrage).", instanceId, purged);
    }

    /** @return true si la présence en ligne est active (id valide + table prête). */
    public static boolean isEnabled() {
        return enabled;
    }

    /**
     * Enregistre la connexion d'un joueur (UPSERT : réinitialise {@code since} = maintenant).
     * UPSERT et non INSERT sec afin de récupérer proprement un éventuel résidu (crash précédent
     * sans DELETE, ou INSERT concurrent).
     */
    public static void add(int userId) {
        if (!enabled) {
            return;
        }

        Connection sqlConnection = null;
        PreparedStatement preparedStatement = null;

        try {
            long ts = now();
            sqlConnection = Storage.getStorage().getConnection();
            preparedStatement = Storage.getStorage().prepare(
                    "INSERT INTO online_players (instance_id, user_id, since, updated_at) VALUES (?, ?, ?, ?) "
                            + "ON DUPLICATE KEY UPDATE since = VALUES(since), updated_at = VALUES(updated_at)",
                    sqlConnection);
            preparedStatement.setString(1, instanceId);
            preparedStatement.setInt(2, userId);
            preparedStatement.setLong(3, ts);
            preparedStatement.setLong(4, ts);
            preparedStatement.execute();
        } catch (Exception e) {
            Storage.logError(e);
        } finally {
            Storage.closeSilently(preparedStatement);
            Storage.closeSilently(sqlConnection);
        }
    }

    /**
     * Supprime la présence d'un joueur (déconnexion). Borné à cette instance.
     */
    public static void remove(int userId) {
        if (!enabled) {
            return;
        }

        Connection sqlConnection = null;
        PreparedStatement preparedStatement = null;

        try {
            sqlConnection = Storage.getStorage().getConnection();
            preparedStatement = Storage.getStorage().prepare(
                    "DELETE FROM online_players WHERE instance_id = ? AND user_id = ?", sqlConnection);
            preparedStatement.setString(1, instanceId);
            preparedStatement.setInt(2, userId);
            preparedStatement.execute();
        } catch (Exception e) {
            Storage.logError(e);
        } finally {
            Storage.closeSilently(preparedStatement);
            Storage.closeSilently(sqlConnection);
        }
    }

    /**
     * Battement de cœur (toutes les 60 s) : lit la liste vivante en mémoire puis réconcilie la
     * table avec elle. Résout deux dérives :
     * <ul>
     *   <li>présence dont l'INSERT au login a échoué (recréée par l'UPSERT) ;</li>
     *   <li>fantôme laissé par une déconnexion brutale non disposée (supprimé par le DELETE).</li>
     * </ul>
     * Lit {@link PlayerManager#getPlayers()} (CopyOnWriteArrayList — itération sûre).
     */
    public static void heartbeatTick() {
        if (!enabled) {
            return;
        }

        try {
            Set<Integer> online = new HashSet<>();

            for (Player player : PlayerManager.getInstance().getPlayers()) {
                if (player != null && player.isLoggedIn() && player.getDetails() != null) {
                    online.add(player.getDetails().getId());
                }
            }

            reconcile(online);
        } catch (Exception e) {
            Storage.logError(e);
        }
    }

    /**
     * Réconcilie la table avec l'ensemble {@code online} des joueurs réellement connectés.
     *
     * <p>Course heartbeat / déconnexion : le DELETE borne tout fantôme à un cycle au maximum
     * (≈ 60 s). Un joueur qui se déconnecte juste après le snapshot sera upserté ici puis
     * supprimé par {@link #remove(int)} (synchrone) et/ou au cycle suivant. {@code since} est
     * TOUJOURS préservé (l'UPSERT ne met à jour que {@code updated_at}).</p>
     *
     * @param online ids des joueurs connectés (snapshot). Vide = aucune présence pour l'instance.
     */
    private static void reconcile(Set<Integer> online) {
        long ts = now();

        // 1) UPSERT des présents — préserve `since`, ne rafraîchit que `updated_at`.
        if (!online.isEmpty()) {
            Connection sqlConnection = null;
            PreparedStatement preparedStatement = null;

            try {
                sqlConnection = Storage.getStorage().getConnection();
                preparedStatement = Storage.getStorage().prepare(
                        "INSERT INTO online_players (instance_id, user_id, since, updated_at) VALUES (?, ?, ?, ?) "
                                + "ON DUPLICATE KEY UPDATE updated_at = VALUES(updated_at)",
                        sqlConnection);

                for (int userId : online) {
                    preparedStatement.setString(1, instanceId);
                    preparedStatement.setInt(2, userId);
                    preparedStatement.setLong(3, ts);
                    preparedStatement.setLong(4, ts);
                    preparedStatement.addBatch();
                }

                preparedStatement.executeBatch();
            } catch (Exception e) {
                Storage.logError(e);
            } finally {
                Storage.closeSilently(preparedStatement);
                Storage.closeSilently(sqlConnection);
            }
        }

        // 2) DELETE des absents — borné à cette instance. Snapshot vide => purge totale de
        //    l'instance (jamais de « NOT IN ()» invalide).
        Connection sqlConnection = null;
        PreparedStatement preparedStatement = null;

        try {
            sqlConnection = Storage.getStorage().getConnection();

            if (online.isEmpty()) {
                preparedStatement = Storage.getStorage().prepare(
                        "DELETE FROM online_players WHERE instance_id = ?", sqlConnection);
                preparedStatement.setString(1, instanceId);
            } else {
                StringBuilder sql = new StringBuilder(
                        "DELETE FROM online_players WHERE instance_id = ? AND user_id NOT IN (");
                for (int i = 0; i < online.size(); i++) {
                    sql.append(i == 0 ? "?" : ", ?");
                }
                sql.append(")");

                preparedStatement = Storage.getStorage().prepare(sql.toString(), sqlConnection);
                preparedStatement.setString(1, instanceId);

                int index = 2;
                for (int userId : online) {
                    preparedStatement.setInt(index++, userId);
                }
            }

            preparedStatement.execute();
        } catch (Exception e) {
            Storage.logError(e);
        } finally {
            Storage.closeSilently(preparedStatement);
            Storage.closeSilently(sqlConnection);
        }
    }

    /**
     * Crée la table si absente (filet de sécurité idempotent — la migration reste la référence).
     * Schéma strictement identique à {@code 2026-11-29_online_players.sql}.
     *
     * @return true si la table est disponible à l'issue de l'appel.
     */
    private static boolean ensureTable() {
        Connection sqlConnection = null;
        PreparedStatement preparedStatement = null;

        try {
            sqlConnection = Storage.getStorage().getConnection();
            preparedStatement = Storage.getStorage().prepare(
                    "CREATE TABLE IF NOT EXISTS online_players ("
                            + "instance_id VARCHAR(32) NOT NULL, "
                            + "user_id INT NOT NULL, "
                            + "since BIGINT NOT NULL, "
                            + "updated_at BIGINT NOT NULL, "
                            + "PRIMARY KEY (instance_id, user_id), "
                            + "KEY k_updated (updated_at)"
                            + ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
                    sqlConnection);
            preparedStatement.execute();
            return true;
        } catch (Exception e) {
            Storage.logError(e);
            return false;
        } finally {
            Storage.closeSilently(preparedStatement);
            Storage.closeSilently(sqlConnection);
        }
    }

    /**
     * Avertissement NON bloquant : si des présences récentes (&lt; 180 s) existent déjà sous ce
     * même {@code instance_id}, c'est probablement qu'une autre instance tourne avec le même id
     * (collision de configuration). On loggue, on ne bloque pas — la purge qui suit nettoie.
     */
    private static void warnIfInstanceAlreadyLive() {
        Connection sqlConnection = null;
        PreparedStatement preparedStatement = null;
        ResultSet resultSet = null;

        try {
            sqlConnection = Storage.getStorage().getConnection();
            preparedStatement = Storage.getStorage().prepare(
                    "SELECT COUNT(*) FROM online_players WHERE instance_id = ? AND updated_at >= ?",
                    sqlConnection);
            preparedStatement.setString(1, instanceId);
            preparedStatement.setLong(2, now() - RECENT_WINDOW_SECONDS);
            resultSet = preparedStatement.executeQuery();

            if (resultSet.next() && resultSet.getInt(1) > 0) {
                log.warn("[online_players] {} présence(s) récente(s) déjà en base pour "
                        + "instance.id='{}' — une autre instance utilise-t-elle le même id ? "
                        + "La purge de démarrage va les effacer.", resultSet.getInt(1), instanceId);
            }
        } catch (Exception e) {
            Storage.logError(e);
        } finally {
            Storage.closeSilently(resultSet);
            Storage.closeSilently(preparedStatement);
            Storage.closeSilently(sqlConnection);
        }
    }

    /**
     * Purge toutes les présences de CETTE instance (démarrage). Jamais celles d'une autre.
     *
     * @return le nombre de lignes supprimées (0 en cas d'erreur).
     */
    private static int clearInstance() {
        Connection sqlConnection = null;
        PreparedStatement preparedStatement = null;

        try {
            sqlConnection = Storage.getStorage().getConnection();
            preparedStatement = Storage.getStorage().prepare(
                    "DELETE FROM online_players WHERE instance_id = ?", sqlConnection);
            preparedStatement.setString(1, instanceId);
            return preparedStatement.executeUpdate();
        } catch (Exception e) {
            Storage.logError(e);
            return 0;
        } finally {
            Storage.closeSilently(preparedStatement);
            Storage.closeSilently(sqlConnection);
        }
    }
}
