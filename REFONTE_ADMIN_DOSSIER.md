# Dossier de préparation — Refonte globale de l'Administration HabboretroV14

> **Phase 0 — Audit & préparation uniquement.** Aucune ligne de code modifiée, aucune
> migration, aucune suppression, aucun déplacement, aucun commit. Document de référence
> à valider avant toute intervention.
>
> **Établi le** : 2026-11-22 · **Sur** : dépôt `Orms051/HabboretroV14`, branche `main`
> (dernier commit `f135ef0`), + branches `feat/apparence-ui-2.0` (PR #94) et
> `feat/admin-apparence-looks` (PR #93).
>
> **Convention de fiabilité** :
> 🟦 **Vérifié** = lu dans le code aujourd'hui (fichier:ligne donnés).
> 🟨 **Repris** = issu de `AUDIT_COUVERTURE_ADMIN.md` (11/10/2026, `index.php` ≈ 4 450 l.)
> et à re-contrôler sur le code actuel (9 655 l.).
> 🟧 **Supposé** = hypothèse de conception, non prouvée dans le code.

---

## 0. Méthode & périmètre

L'administration est **un seul fichier** `Server/www/admin/index.php` de **9 655 lignes
(864 Ko)** 🟦, complété par 4 fichiers `inc/` récents :

| Fichier | Lignes 🟦 | Rôle |
|---|---|---|
| `admin/index.php` | 9 655 | Routeur + 150 handlers POST + ~45 pages + CSS + JS, tout en un |
| `admin/inc/looks.php` | 1 223 | Module Apparence (vues) — **non câblé dans `index.php` committé** |
| `admin/inc/looks_engine.php` | 1 637 | Moteur Apparence (lecture `figuredata.txt`) |
| `admin/inc/catalogue2.php` | 483 | Catalogue v2 (brouillons/snapshots) — **travail local non fusionné** |
| `admin/inc/catalogue2_engine.php` | 750 | Moteur catalogue v2 — **non fusionné** |

> ⚠️ `index.php`, `catalogue2*.php` et `inc/_looks_tx/` sont **modifiés/non suivis**
> localement (travail en cours). Conformément à la consigne, **ils ne seront pas
> touchés** par cette phase ni par la refonte tant que le catalogue n'est pas stabilisé.

---

## 1. Inventaire complet (vérifié)

### 1.1 Le menu actuel — `nav_groups()` 🟦 (`index.php:2214`)

Le menu latéral est **déjà groupé** en 8 familles :

| Groupe | Clés de page (`?p=`) |
|---|---|
| *(Accueil, sans titre)* | `dashboard`, `search`, `stats`, `alerts` |
| **Site & contenus** | `sitemgr`, `news` |
| **Joueurs** | `users`, `badges`, `ranks`, `staff` |
| **Modération & assistance** | `messages`, `moderation`, `homemod`, `commandes`, `wordfilter`, `audit` |
| **Hôtel & appartements** | `rooms`, `navcats`, `models`, `gamemaps`, `bots`, `games`, `looks` |
| **Catalogue & économie** | `catalogue2`, `packages`, `furni`, `convert`, `trax`, `recycler`, `vouchers` |
| **Animations** | `events`, `bus` |
| **Technique** | `settings`, `security`, `maintenance`, `textes`, `access`, `mysql`, `server`, `journal` |

### 1.2 Les 45 pages routées 🟦 (`index.php:2124-2194`)

`news, models, packages, furni, trax, gamemaps, events, recycler, vouchers, rooms,
catalogue, catalogue2, looks, navcats, convert, bots, users, messages, alerts, sitemgr,
homemod, user, badges, ranks, staff, games, moderation, veille, stats, bus, commandes,
settings, access, audit, search, textes, mysql, server, journal, wordfilter, security,
maintenance` + `dashboard` (défaut).

`sitemgr` a 13 sous-sections 🟦 (`index.php:2813`) : `allcontent, pagesnav, linkcheck,
news, carousel, accueil/blocs, events, media, apparence, ressources, hometitres,
settings, history`.

### 1.3 Les ~150 handlers POST 🟦 (`index.php:333-2076`)

Un gigantesque `switch($action)` : CRUD joueurs (`user_*`), conversations/messagerie
(`conv_*`, 15 actions), badges, staff/permissions (`staff_perms_save`, `vip_set`),
catalogue v1 (`cat_*`) **et** v2 (`cat2_*`, 25 actions), apparence (`looks_*`, 14),
navigation site (`nav_*`, `site_*`, `sitepage_*`), home-mod (`hm_*`), sécurité
(`sec_*`), CFH (`cfh_*`), serveur (`srv_*`), meubles (`furni_*`)…

### 1.4 Permissions & rangs 🟦

- **Entrée admin** : `ADMIN_MIN_RANK = 2` (CM) 🟦 (`index.php:20,163,180`).
- **Défaut onglet sensible** : `MIN_RANK = 5` 🟦 (`index.php:19`).
- **Gating** : `tab_allowed($tab)` → compare `rank` à `tab_min($tab)` 🟦 (`index.php:2235`),
  qui lit la table **`admin_tab_perms`** (surcharge) ou `tab_default_rank()` 🟦
  (`index.php:2203`).
- **Rangs par défaut** 🟦 : CM(2) = dashboard/news/events/sitemgr ; 6 = homemod/veille ;
  **7 = mysql, server, settings, ranks, staff, textes, access, audit, convert, journal,
  security, maintenance, looks**.
- **Garde-fou anti-escalade** : `is_protected_target()` interdit d'agir sur un compte de
  rang ≥ au sien 🟦 (`index.php:129,286`). `loginas` réservé rang 7 🟦 (`index.php:283`).
- **CSRF** : `csrf_field()` / `csrf_check()` (hash_equals) 🟦 (`index.php:109-111`),
  présent sur les formulaires POST.
- **Granularité** : **par onglet uniquement** (un seul rang mini). Pas de distinction
  *consulter / modifier / publier / action sensible* 🟨.

### 1.5 Socle technique commun 🟦

- **Thème** : 8 thèmes génériques « repris de Cadurix » (`ardoise, bleu_medical, menthe,
  sable, nuit_bleue, carbone, ambre, indigo`) 🟦 (`index.php:82-93`), police **Plus
  Jakarta Sans** 🟦 (`index.php:9181`). → **identité SaaS, pas Habbo** (voir §5).
- **CSS** : ~500 lignes inline à partir de `index.php:9182` (variables `--bg/--panel/
  --sidebar/--acc`…). Sidebar `.side` 238 px 🟦 (`index.php:9185`).
- **AJAX** : pattern **`<form class="js" data-reload>`** soumis en `fetch` (`ajax=1`),
  `data-confirm="…"` pour confirmation, `is_ajax()` 🟦 (`index.php:122`). **22 blocs
  `<script>` et 6 blocs `<style>`** disséminés 🟦 → pas de socle JS/CSS unique.
- **Fenêtres** : **il n'existe aucun vrai système de modale** 🟦. Le seul fragment
  « modale » est le journal CFH chargé en AJAX (`index.php:219`). Tout le reste =
  formulaires inline, `<details>` dépliants, et `confirm()` natif du navigateur.

---

## 2. Anomalies, bugs & risques (fichier:ligne)

### 2.1 Corrigés depuis l'audit d'octobre 🟦
- **Dashboard exposait le journal admin sans contrôle d'accès** → **corrigé** : désormais
  gardé par `tab_allowed('audit')` 🟦 (`index.php:5112`). Le dashboard a aussi gagné une
  section « À TRAITER » 🟦 (`index.php:5139`).
- Secret de réinit mot de passe retiré du journal, formulaire import Apparence fermé,
  `site_bg_*` ouverts — corrigés en PR #13 🟨.

### 2.2 Encore présents / à corriger
| # | Constat | Emplacement | Gravité |
|---|---|---|---|
| A | **`clear_hand` vide TOUT l'inventaire** (`DELETE FROM items WHERE user_id=? AND room_id=0`) — pas de ciblage de l'objet coincé. Le libellé a été rendu honnête (« Vider TOUT ») mais l'action reste globale. | 🟦 `index.php:1609` (UI `5765`, `7245`) | Moyenne (perte de données volontaire mais non ciblée) |
| B | **Compteur de bans « actifs » sans filtre d'échéance** : `SELECT COUNT(*) FROM users_bans` compte aussi les bans expirés. | 🟦 `index.php:5127` (dashboard) | Faible (affichage faussé) · à auditer aussi dans la liste modération 🟨 |
| C | **Explorateur MySQL = toutes les tables, aucune colonne masquée** : la « liste blanche » est en fait `SHOW TABLES` (tout), et les lignes sont affichées telles quelles → la colonne `password` (hash argon2id) de `users` est **visible** (rang 7). | 🟦 `page_mysql` (`index.php` ~5300) | Moyenne (exposition de hash ; rang 7 seulement) |
| D | **`_emu_stop.ps1` force l'arrêt de Kepler** (`Stop-Process -Force`) sans sauvegarde propre. | 🟨 `admin/_emu_stop.ps1` | Moyenne (risque de perte d'état en jeu) — *partiellement traité via RCON `shutdown` selon mémoire, à re-vérifier* |
| E | **Logs de chat plafonnés à 100**, filtre joueur seul (pas de salle/période/pagination). | 🟨 modération | Faible |
| F | **Deux éditeurs d'actualités** sur la même table `site_news`. | 🟨 `sitemgr` news vs `news` | Faible (confusion) |
| G | **Incohérence de libellés de rang** (« rang 6 = admin max » vs config rang 7). | 🟨 textes | Cosmétique |

> Les lignes 🟨 datent de l'audit d'octobre : **à re-confirmer** sur le code actuel avant
> correction (l'index a doublé de taille depuis).

### 2.3 Risques structurels (conception)
- **Monolithe de 9 655 lignes** : tout changement touche un fichier partagé → conflits Git
  fréquents (déjà visibles entre PR #93/#94 et le catalogue2 local), revue difficile,
  risque de régression transverse. **C'est le risque n°1 du projet.**
- **~29 sauvegardes `.bak`/`_staged` de `index.php` et `kepler.jar`** dans l'arbre
  (voir dossier réorganisation) → confusion sur « quelle est la version vivante ».

---

## 3. Doublons & routes anciennes (vérifié)

| Constat | Détail | Reco |
|---|---|---|
| **`catalogue` (v1) vs `catalogue2`** 🟦 | `?p=catalogue` → `page_catalogue()` reste routé (`index.php:2134`) mais **absent du menu** (seul `catalogue2` y est). C'est l'ancienne version, encore accessible en direct. | Garder v1 routé tant que v2 non stabilisé ; retirer v1 du code une fois v2 fusionné. **Ne rien supprimer maintenant** (catalogue2 est du travail local non fusionné). |
| **`looks` mal rangé** 🟦 | Dans le groupe *Hôtel & appartements*, alors que c'est de l'**apparence/ressources**. | Déplacer dans un futur groupe *Apparence & ressources* (§4). |
| **`navcats` mal rangé** 🟨 | Catégories navigateur dans *Catalogue & économie* ; c'est de l'**Hôtel** (déjà le cas aujourd'hui — OK). | Vérifier au moment du menu. |
| **Deux éditeurs d'actualités** 🟨 | `?p=news` et `sitemgr&sec=news` écrivent `site_news`. | Converger vers un seul (dans *Site & contenus*). |
| **`alerts` / `veille`** 🟦 | `veille` = `page_alerts()` avec `sec=veille` (`index.php:2180`). Même page, deux entrées. | OK (deux vues d'un même outil), à clarifier au menu. |
| **Réinit mot de passe mêlée à la messagerie** 🟨 | File de récupération dans `messages`. | Séparer en file dédiée. |

> **Aucune suppression recommandée en l'état.** Chaque doublon ci-dessus a une dépendance
> (route directe, travail non fusionné, ou historique). La convergence se fera **après**
> fusion du catalogue2 et stabilisation de l'apparence.

---

## 4. Nouveau menu latéral proposé

Réorganisation **à iso-fonction** (on ne déplace que l'étiquette/le groupe, pas le code) :

```
🏠 ACCUEIL
   • Tableau de bord        (dashboard)
   • Recherche globale      (search)
   • Statistiques           (stats)
   • À traiter / Alertes    (alerts)        ← badge compteur « à traiter »

👥 COMMUNAUTÉ
   • Joueurs                (users)
   • Fiche joueur           (user — ouverte depuis la liste)
   • Badges                 (badges)
   • Rangs & grades         (ranks)
   • Équipe (staff)         (staff)

🛡️ MODÉRATION & ASSISTANCE
   • Messagerie             (messages)       ← badge non-lus
   • Modération / CFH       (moderation)     ← badge appels d'aide
   • Habbo Homes            (homemod)
   • Filtre de mots         (wordfilter)
   • Veille / signalements  (veille)
   • Journal admin          (audit)

🏨 HÔTEL
   • Salles & décors        (rooms)
   • Catégories navigateur  (navcats)
   • Modèles de salles      (models)
   • Cartes de jeux         (gamemaps)
   • Bots                   (bots)
   • Jeux & classements     (games)

🛒 CATALOGUE & ÉCONOMIE
   • Catalogue              (catalogue2)     ← badge « brouillon en cours »
   • Packs                  (packages)
   • Meubles (définitions)  (furni)
   • Recycleur / Ecotron    (recycler)
   • Codes promo            (vouchers)
   • Convertir furni        (convert)        ← marqué « outil technique »

🎨 APPARENCE & RESSOURCES
   • Vêtements & couleurs   (looks)          ← déplacé depuis Hôtel
   • Trax (musiques)        (trax)
   • Ressources Homes       (sitemgr&sec=ressources)

📰 SITE & CONTENUS
   • Gestion du site        (sitemgr)
   • Actualités             (news → à unifier)
   • Animations & Infobus   (events, bus)

⚙️ SYSTÈME & SÉCURITÉ
   • Réglages               (settings)
   • Sécurité               (security)
   • Maintenance            (maintenance)
   • Commandes en jeu       (commandes)
   • Textes du jeu          (textes)
   • Accès & permissions    (access)
   • Explorateur MySQL      (mysql)
   • Serveur (Kepler)       (server)
   • Journal technique      (journal)
```

**Exigences UX** : icône par groupe, groupes repliables (mémorisés en cookie), page active
mise en valeur, **compteurs de notifications** (à traiter / non-lus / CFH / brouillon),
mode compact (replier en barre d'icônes — le bouton `☰ toggleSidebar()` existe déjà 🟦
`index.php:9547`), navigation identique sur toutes les pages.

> Changement **purement déclaratif** dans `nav_groups()` + libellés : **aucun handler, aucune
> URL cassée**. C'est le premier lot, le moins risqué.

---

## 5. Charte graphique « Habbo 2007–2009 »

### 5.1 Constat
L'admin actuel est un **dashboard SaaS générique** (Plus Jakarta Sans, 8 thèmes pastel) 🟦.
Il faut une **identité Habbo d'époque** tout en gardant l'ergonomie moderne.

### 5.2 Palette de référence (jetons CSS proposés)
| Jeton | Valeur | Usage |
|---|---|---|
| `--hb-blue` | `#003B8E` | Bleu Habbo principal (barres de titre, header) |
| `--hb-blue-2` | `#2E6CB5` | Bleu dégradé / survol |
| `--hb-sky` | `#C9DEF2` | Bleu clair (fonds de section, en-têtes de tableau) |
| `--hb-ink` | `#1A2A3A` | Texte principal |
| `--hb-grey` | `#E7ECF1` | Gris clair (fond de page) |
| `--hb-panel` | `#FFFFFF` | Fond des panneaux |
| `--hb-line` | `#9FB8D0` | Bordures bleutées (cadres caractéristiques) |
| `--hb-yellow` | `#FFCC00` | Accent Habbo (badges, cadre « Home », mises en avant) |
| `--hb-green` | `#7AB317` | Succès / en ligne |
| `--hb-red` | `#D0021B` | Danger / ban |

### 5.3 Composants d'époque
- **Barre supérieure** bleue pleine largeur avec logo pixel « Habbo » + fil d'Ariane.
- **Panneaux** blancs à **bordure bleue 1 px + coin légèrement arrondi (4–6 px)** et
  **en-tête de section** sur bande `--hb-sky` (le fameux bandeau de titre Habbo).
- **Boutons** biseautés : bleu plein (action principale), blanc bordé (secondaire), jaune
  (mise en avant), rouge (danger) — coins arrondis, ombre portée douce.
- **Tableaux** : en-tête `--hb-sky`, lignes zébrées très légères, hover bleu pâle.
- **Typo** : **Verdana/Tahoma** (web-safe d'époque) pour le corps ; une police pixel
  (type *Volter*/substitut) réservée au logo et aux grands titres — jamais pour les
  paragraphes (lisibilité).
- **Champs de formulaire** : fond blanc, bordure `--hb-line`, focus bleu.
- **Alertes/flash** : bandeaux colorés arrondis (info bleu, succès vert, danger rouge),
  cohérents partout.

### 5.4 Règle
**Une seule feuille de style commune** définit tous ces composants. Aucune page ne
redéfinit son propre style. Les classes actuelles (`.panel`, `.ph`, `.clean`, `.sm-btn`,
`.mini`, `.kpi`…) sont **conservées et re-stylées** → les pages existantes héritent du
nouveau look **sans réécriture**.

> La **maquette HTML** jointe (artefact) matérialise cette charte et sert de **référence
> CSS unique** pour toutes les futures pages.

---

## 6. Cadre commun (bibliothèque de composants)

Objectif : extraire du monolithe un **socle réutilisable**, sans réécrire les pages.

| Composant | Forme cible | Existant à recycler 🟦 |
|---|---|---|
| **Coquille** (header + sidebar + zone contenu) | 1 fonction `admin_shell_open()/close()` | header/sidebar actuels `index.php:9500+` |
| **Panneau** | `panel($titre, $corps, $actions)` | `.panel` + `.ph` |
| **Tableau** | `data_table($cols, $rows, $opts)` | `.clean` |
| **Boutons** | classes `.btn .btn--primary/ghost/danger/gold` | `.sm-btn`, `.mini`, `.ghost` |
| **Barre d'outils** (recherche + filtres + menus) | `toolbar()` | `.sm-menu-*` (déjà bien fait, `index.php:6203`) |
| **Formulaire AJAX** | `form class="js" data-reload` (conservé) | déjà en place 🟦 |
| **Flash/alertes** | `flash()` + bandeau commun | `flash()` `index.php:112` |
| **KPI/tuiles** | `kpi($val,$label,$ton)` | `.kpi` (déjà uniformisé côté Apparence) |
| **Pagination** | `pager($total,$page,$url)` | éparse → à unifier |
| **Badge compteur** | `nav_badge($n)` | nouveau (menu §4) |

> Ces composants seront d'abord créés dans un `admin/inc/ui.php` **inclus par `index.php`**,
> puis les pages migreront une à une vers eux. **Pas de big-bang.**

---

## 7. Système de fenêtres centrales (modales)

Il n'existe pas aujourd'hui 🟦 → **à créer**, en un seul composant générique.

### 7.1 Principe
Une div overlay `#modal` (fond assombri `rgba(0,0,0,.5)` + léger flou) + une fenêtre
centrale `.modal-win` (barre de titre bleue Habbo, bouton ✕, corps à **défilement
interne**, pied d'actions). Ouverte en JS, **contenu chargé en AJAX** (réutilise
`is_ajax()`/`?ajax=1` déjà présents 🟦).

### 7.2 Types prévus
| Type | Usage | Exemple |
|---|---|---|
| `modal:view` | Consultation d'une fiche (lecture seule) | aperçu d'un joueur, d'un meuble |
| `modal:edit` | Modification d'un élément | éditer un pack, un bot |
| `modal:confirm` | Confirmation d'action (remplace `confirm()`) | ban, suppression |
| `modal:diff` | Aperçu avant/après | brouillon catalogue, apparence |
| `modal:result` | Résultat d'une opération | rapport de distribution, import |
| `modal:picker` | Sélection d'un élément | choisir un meuble/badge/salle |

### 7.3 Règle d'usage
**Les pages principales gardent une navigation normale** (URL, rechargement). La modale
ne sert qu'aux **fiches, éditions ponctuelles, confirmations et aperçus** — jamais pour
remplacer la navigation entre sections. Uniforme sur toute l'admin (même barre de titre,
même fermeture Échap/clic-hors, même tailles S/M/L).

---

## 8. Refonte fonctionnelle, page par page

> Synthèse (🟨 reprise de l'audit d'octobre + 🟦 vérifs du jour). **Garder** ce qui marche,
> **ajouter** du pratique, pas seulement du visuel.

### Accueil
- **Dashboard** 🟦 : déjà refait (section « À traiter » + gating audit). *Ajouter* : filtre
  d'échéance sur les bans (bug B), vue « ma file » par rang.
- **Recherche** 🟦 : 🟢 bon. *Ajouter* : filtres par type, ouverture des fiches en `modal:view`.
- **Stats** : conserver (graphes SVG maison). *Ajouter* : plages de dates.

### Communauté
- **Joueurs** 🟨 : sortir le gros formulaire de création dans une `modal:edit` « Créer ».
- **Fiche joueur** 🟨 : déjà en onglets (travail récent). Relier inventaire/sanctions/IP en
  vue transversale ; actions sensibles en `modal:confirm`.
- **Badges / Rangs / Équipe** 🟦🟨 : galerie + recherche ; afficher les **droits en jeu**
  (fuserights, `staff_perms_save` existe 🟦) lisiblement.

### Modération & assistance
- **Messagerie** 🟨 : séparer la file « récupération mot de passe » des conversations.
- **Modération/CFH** 🟨 : logs chat avec salle/période/pagination (bug E) ; ciblage de
  l'objet coincé au lieu de vider toute la main (bug A).
- **Habbo Homes, Filtre de mots, Veille, Journal** : conserver ; filtres + détail
  avant→après pour le journal.

### Hôtel
- **Salles/Modèles/Bots/Jeux/Cartes** 🟨 : aperçus (plan de salle, grille de jeu),
  validations de dimensions, motifs obligatoires sur corrections de points.

### Catalogue & économie
- **Catalogue2** : finaliser (brouillon/snapshot/publication) — **chantier en cours, hors
  périmètre de cette phase**. Packs : sélection visuelle des IDs. Vouchers : suivi
  d'utilisation. Convert : marqué « outil technique expérimental ».

### Apparence & ressources
- **Looks** : voir §12 (intégration dédiée).

### Site & contenus
- **Actualités** 🟨 : unifier les deux éditeurs. **Événements/Infobus** : partie éditoriale
  à construire (aujourd'hui 📄/⬜).

### Système & sécurité
- **Réglages** 🟨 : interrupteurs/unités/défauts au lieu de texte libre.
- **MySQL** 🟦 : renommer « Explorateur », **masquer `password`/colonnes sensibles** (bug C).
- **Accès** 🟨 : passer de « 1 rang/onglet » à **consulter/modifier/publier/sensible**.
- **Serveur** 🟨 : fiabiliser l'arrêt (RCON `shutdown`, pas `kill`), vérifier le redémarrage.

---

## 9. Architecture technique cible

**Objectif : sortir du mono-fichier, par étapes, sans casser l'existant ni le catalogue non
fusionné.**

```
admin/
├── index.php                 ← routeur mince : session, auth, dispatch, inclusion du socle
├── inc/
│   ├── bootstrap.php          ← db(), helpers (h, csrf, flash, redirect), sécurité
│   ├── auth.php               ← login admin, rangs, tab_allowed(), is_protected_target()
│   ├── ui.php                 ← cadre commun : shell, panel, table, boutons, toolbar, modale
│   ├── nav.php                ← nav_groups(), rendu sidebar, badges compteurs
│   ├── theme.php              ← charte Habbo (variables + CSS commun) ← 1 seule source
│   ├── modules/
│   │   ├── players.php        (users, user, badges, ranks, staff)
│   │   ├── moderation.php     (messages, moderation, homemod, wordfilter, veille, audit)
│   │   ├── hotel.php          (rooms, navcats, models, gamemaps, bots, games)
│   │   ├── catalogue.php      (catalogue2, packages, furni, recycler, vouchers, convert)
│   │   ├── appearance.php     (looks → inc/looks*.php, trax, ressources)
│   │   ├── site.php           (sitemgr, news, events, bus)
│   │   └── system.php         (settings, security, maintenance, commandes, textes,
│   │                           access, mysql, server, journal)
│   ├── looks.php / looks_engine.php            (existants, à rattacher)
│   └── catalogue2.php / catalogue2_engine.php  (existants, à fusionner d'abord)
└── data/ (commands.*), tools/ (gen_commands)   (existants)
```

**Principes** : un routeur mince ; permissions centralisées (`tab_allowed`) ; une gestion
d'erreurs/CSRF homogène ; les actions AJAX/POST déplacées avec leur page dans leur module.
**Migration progressive** : on extrait un module à la fois depuis `index.php`, en gardant
les mêmes URLs (`?p=…`) et les mêmes `action=` POST → **zéro rupture côté client**.

---

## 10. Plan de migration progressif (ordre proposé)

| Lot | Contenu | Risque | Réversible ? |
|---|---|---|---|
| **0** | Fusionner d'abord **catalogue2** (travail local) pour figer `index.php`. | Moyen | Oui (branche) |
| **1** | **Menu §4** : regrouper/réétiqueter `nav_groups()` + icônes + repli + badges. | **Faible** | Trivial |
| **2** | **Charte §5** : `theme.php` (variables Habbo) + re-style des classes communes. Aucune structure HTML changée. | Faible | Oui |
| **3** | **Cadre commun §6** : créer `inc/ui.php` (panel/table/boutons/toolbar) ; le brancher sans migrer les pages. | Faible | Oui |
| **4** | **Modale §7** : composant `modal:*` + 1 page pilote (fiche joueur en `modal:view`). | Faible | Oui |
| **5** | **Extraction modulaire §9**, un module à la fois (ordre : players → moderation → hotel → site → system → catalogue → appearance). | Moyen | Oui (par module) |
| **6** | **Correctifs §2** (bugs A–G) au fil des modules concernés. | Faible | Oui |
| **7** | **Nouvelles fonctions §8** (filtres, aperçus, unification actualités, accès granulaire). | Variable | Oui |

**Chaque lot = 1 branche + 1 PR**, testé en local puis déployé FTP par Yoann. Jamais sur
`main`/LIVE directement.

---

## 11. Risques, dépendances & tests

- **Dépendance forte** : le catalogue2 non fusionné partage `index.php`. **Lot 0 obligatoire
  avant toute extraction** sinon conflits garantis.
- **`inc/looks*.php` non câblés** dans `index.php` committé (voir §12).
- **CRLF** : conserver les fins de ligne Windows (pièges connus du projet).
- **Pas de CI** sur le dépôt (déploiement manuel) → tests = **manuels**, en session rang 7,
  sur Chrome/Basilisk, après chaque lot.
- **Tests de non-régression minimaux** par lot : login admin, chaque page du groupe touché
  s'affiche, un POST de chaque type réussit (CSRF OK), permissions respectées (un rang 2 ne
  voit pas les onglets rang 7), le jeu/clients ne sont pas impactés (aucune URL client
  modifiée).

---

## 12. Intégration du module Apparence (PR #93 vs #94)

### 12.1 Ce qui a été vérifié 🟦
| | PR #93 (`feat/admin-apparence-looks`) | PR #94 (`feat/apparence-ui-2.0`) |
|---|---|---|
| État | OPEN, base `main` | OPEN, base `main` |
| `inc/looks.php` | **+169** l. (socle lecture seule) | **+1 223** l. (version complète) |
| `inc/looks_engine.php` | **+287** l. | **+1 637** l. |
| `admin/index.php` | **+7/−3** (⇒ **câble le routage `?p=looks`**) | **non touché** |
| Migrations SQL | non | **+4** (`looks_drafts`, `_drafts_hc`, `_snapshots`, `_draft_baseline`) |

### 12.2 Le conflit, en clair
- **#93 apporte le câblage `index.php`** (`case 'looks'`) mais une version **ancienne et
  réduite** du module.
- **#94 apporte le module complet + le moteur + les migrations** mais **PAS le câblage
  `index.php`** (il a été exclu volontairement car `index.php` local est enchevêtré avec
  catalogue2).
- Les deux PR **modifient les mêmes 2 fichiers** → **non fusionnables ensemble** tel quel.
- **Le moteur `looks_engine.php` ne doit jamais être modifié** (une revue externe « Correctif
  A/B » s'appuie dessus) — contrainte projet à respecter.

### 12.3 Recommandation (à valider, rien n'est fait)
1. **Ne pas fusionner #93.** Elle est entièrement **remplacée** par #94 (mêmes fichiers,
   version supérieure). → la **fermer** après accord.
2. **Fusionner #94 seule ne suffit pas** : sans le `case 'looks'` dans `index.php`, la page
   n'est pas atteignable. Le câblage (`index.php:2136`, ~7 lignes) devra être réappliqué
   **une fois catalogue2 fusionné** (Lot 0), dans un petit commit dédié.
3. **Jouer les 4 migrations** (`_migrations/2026-11-20_*` + `2026-11-21_*`) en base **avant**
   d'activer le module, puis valider en **rang 7**.
4. **Garde-fou fonctionnel confirmé** 🟦 : le module gère vêtements/couleurs/HC **en
   brouillon**, publication explicite et **snapshotée** ; il **n'écrit jamais** `users.figure`
   ni `figuredata.txt`/les réglages HC LIVE directement. ✅ conforme à l'exigence « ne pas
   modifier les tenues des joueurs ».
5. **Place dans le menu** : groupe **Apparence & ressources** (§4), rang 7 (déjà le défaut
   `tab_default_rank('looks')=7` 🟦).

> **Tests réellement présents dans GitHub** : **aucun** (pas de dossier de tests automatisés
> dans les PR, pas de CI). La validation est donc **manuelle**, à faire par Yoann en jeu.

---

## 13. Ce que je recommande en plus (« si tu as mieux »)

1. **Lot 0 (catalogue2) = préalable absolu.** Tant qu'il reste local, chaque refonte de
   `index.php` entrera en conflit. À stabiliser et fusionner **avant** la refonte admin.
2. **Figer « la version vivante ».** Les ~29 `.bak`/`_staged` de `index.php`/`kepler.jar`
   créent un doute permanent. → voir le **dossier de réorganisation** (`REORGANISATION_PROJET_DOSSIER.md`).
3. **Compteurs « à traiter » dès le Lot 1** : c'est ce qui transforme l'admin en vrai poste
   de pilotage (CFH, non-lus, brouillons, signalements) — fort impact, faible coût.
4. **Thème unique Habbo** : garder **un seul** thème d'époque bien fait plutôt que 8 thèmes
   génériques (simplifie la charte et la maintenance ; un mode sombre « Habbo nuit » peut
   rester en option).
5. **Journal d'audit transverse** : brancher chaque action sensible des futurs modules sur
   `admin_log()` (déjà présent 🟦) pour une traçabilité complète dès la refonte.

---

## Décisions attendues avant de coder (GO explicite)

- [ ] Valider le **découpage du menu** (§4).
- [ ] Valider la **charte Habbo 2007–2009** (§5 + maquette).
- [ ] Valider l'**architecture modulaire cible** (§9) et l'**ordre des lots** (§10).
- [ ] Trancher **PR #93 → fermeture**, **#94 → fusion différée après Lot 0** (§12).
- [ ] Confirmer **Lot 0 (catalogue2) en préalable**.

*Aucune de ces actions n'est engagée : ce document est une proposition.*
