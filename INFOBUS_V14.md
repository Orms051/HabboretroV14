# INFOBUS V14 — chantier terminé (2026-12-02)

Salles : 34 « Le Parc » (park_a) · 35 « L'Infobus » (park_b).
Cast maître : hh_room_park.cct (scripts, portes, kiosque HUBU, questions/votes,
embarquement) — toujours en 2e position, jamais substitué.

**Serveur réellement utilisé** : l'installation **locale Kepler + MariaDB `v14`** EST
notre serveur de production. Il n'existe pas de second environnement distinct :
tout ce qui est appliqué ici (base `v14`, fichiers de `Server/www/`) est en service.

## A. Habillages (6) — sélecteur Administration → Salles & décors
Décor = ccts au format strict : hh_room_park_<variante>,hh_room_park (maître en 2e).

| Variante | Label admin           | Cast d'habillage            | Présent |
|----------|-----------------------|-----------------------------|---------|
| general  | 🚌 Générique          | hh_room_park_general.cct    | oui     |
| fr       | 🇫🇷 France (UNICEF)    | hh_room_park_fr.cct         | oui (actif) |
| uk       | 🇬🇧 Royaume-Uni (FRANK)| hh_room_park_uk.cct         | oui     |
| ca       | 🇨🇦 Canada (O.P.P.)    | hh_room_park_ca.cct         | oui     |
| de       | 🇩🇪 Allemagne (Powerchild)| hh_room_park_de.cct      | oui     |
| fi       | 🇫🇮 Finlande (HUBU/EOPH)| hh_room_park_fi.cct        | oui     |

Ces **6 apparences sont fonctionnelles** (graphismes complets, validées en jeu).
Habillage actif en base : fr (hh_room_park_fr,hh_room_park) sur les salles 34 et 35.
Variantes présentes sur disque mais NON exposées (hors liste blanche) :
ch, es, it, no, se, us (+ doublons ca_crap, ca_old).

Code : Server/www/admin/index.php (modif NON commitée) —
  INFOBUS_ROOMS=[34,35], INFOBUS_MASTER='hh_room_park', INFOBUS_SKINS (6),
  infobus_ccts($skin), infobus_skin_from_ccts($ccts) [validation serveur stricte,
  refuse tout POST qui retirerait/remplacerait le cast maître].
UI : bloc « 🚌 Habillage de l'Infobus » dans page_rooms() (un bouton/habillage,
  actif surligné, grisé « absent » si le .cct manque).

## B. File d'attente park_a (serpentin) — corrigée en base
public_items, IDs 3453→3458 (x=26, y=6..11), rotation 0 → 4.
Cause : direction d'une flèche = sa seule rotation (Position.getSquareInFront :
0=nord, 2=est, 4=sud, 6=ouest). La colonne x=26 pointait au nord (rot 0),
à contresens → file cassée + collision en 26,6. Corrigé = serpentin vers la porte 28,4.
Exécution : transaction BEGIN NOT ATOMIC (COMMIT si exactement 6 lignes, sinon ROLLBACK),
relecture = 6 lignes à rotation 4.
Sauvegardes (SHA-256 vérifiées) :
  F:\Backups\HabboretroV14\Infobus\Queue_Park_A\backup_6lignes_complet.sql
    sha256 c7c4ba4670bd7e90d3f8f11a3c0bb9bca5fa1f61c4df87312250ef8058e1a2ed
  F:\Backups\HabboretroV14\Infobus\Queue_Park_A\rollback_queue_park_a.sql
    sha256 1244ae58c339787d6a24ca7318e27972b2453793d3350ce0381ca18bd261a64d

## Rechargement en jeu — SANS redémarrer Kepler (vérifié dans le code)
Vider la salle → attendre ≥ 60 s (room.dispose.timer.seconds=60, activé) :
Room.tryDispose() appelle RoomManager.removeRoom() → éviction du cache roomMap.
À l'entrée suivante, RoomManager.getRoomById() repasse par RoomDao.getRoomById()
=> **ccts ET public_items relus depuis la base**. Le rechargement de salle après 60 s
suffit donc POUR LES DEUX (habillage et file d'attente) — aucun redémarrage de Kepler requis.
(:reload NE recharge PAS les public_items — seulement catalogue/items, texts, models, settings.)
Note : le message admin « Redémarre l'émulateur » est conservateur ; le rechargement de salle suffit.

## C. Tests en jeu — VALIDÉS par Yoann (2026-12-02)
6 apparences · intérieur/extérieur · sélecteur admin · embarquement/débarquement ·
portes · questions/votes/résultats · sortie des joueurs · serpentin de la file d'attente.

## Éléments historiques NON retrouvés (à restaurer — hors périmètre)
Distinction à garder en tête :
- **Les 6 apparences (carrosseries) = FONCTIONNELLES** (graphismes complets, cf. §A).
- **Les textes historiques de campagne = À RESTAURER.** Le contenu éditorial par pays
  (kiosque HUBU, liens, partenaires) n'est pas récupéré de façon cohérente :
  external_texts.txt = patchwork hérité — hubu_info lit « Infobus FRANK » (campagne UK)
  + résidus finlandais (EOPH ry), alors que l'habillage actif est fr (UNICEF).
  Fil Santé Jeunes (partenaire France) : ABSENT. NHS (UK) : ABSENT.
  Reconstituer ces textes nationaux = chantier éditorial distinct, à venir.

## État Git
Branche secure/online-players-sources. HEAD 5d79239.
- Server/www/admin/index.php : MODIFIÉ, **non commité** = livrable du chantier (sélecteur, §A).
  Déjà actif sur disque (servi par Laragon). Commit = à la main de Yoann, optionnel.
- external_textsOrigine !!!.txt : non suivi = sauvegarde manuelle préexistante (non liée au chantier).
La correction SQL n'a aucune empreinte dépôt (changement en base `v14` uniquement).
Aucun fichier Java / JAR / cast modifié.
