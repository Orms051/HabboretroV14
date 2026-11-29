# Dossier de préparation — Réorganisation professionnelle du projet HabboretroV14

> **Phase 0 — Audit & proposition uniquement.** Aucune suppression, aucun déplacement,
> aucun renommage, aucun changement de chemin/config/base/LIVE, aucun commit. À valider
> avant toute intervention (GO explicite).
>
> **Établi le** : 2026-11-22 · **Racine auditée** : `C:\laragon\www\HabboretroV14`
> **Coordonné avec** : `REFONTE_ADMIN_DOSSIER.md` (même phase, même règle).

---

## 0. La contrainte qui décide de tout (à lire en premier) 🟦

`C:\laragon\www\HabboretroV14\Server\www` est **simultanément trois choses** :

1. **La racine web LIVE** — vhost Laragon `auto.HabboretroV14.test` → `Server/www`.
   `.htaccess` : `DirectoryIndex v2/index.php index.php index.html` 🟦. **Le site public,
   c'est `Server/www/v2/`** (servi à la racine via réécritures `^/v2/(.+)$ → /$1`) ;
   `Server/www/index.php` = **ancienne V1 gardée pour rollback**.
2. **L'hôte des ressources du client Flash** — `dcr/`, `c_images/`, `web-gallery/`,
   `avatar.php`, `boo.gif`, `crossdomain.xml` : **URLs appelées par le client rev401 et
   par `external_texts`**. Les déplacer = **écran noir / cubes en jeu**.
3. **La maison du serveur Kepler** — `kepler.jar`, `gradle/`, `gradlew`, `Dockerfile`,
   `compose.yml` : lancés **depuis ce dossier** par les lanceurs (`scripts/pack.ps1`,
   `START/STOP-HABBORETROV14.bat`).

De plus `MariaDB/` (484 Mo, données LIVE) est pointé par les lanceurs.

> **Conséquence** : une refonte « `public/ server/ client/` » **brutale casserait la
> vhost, les URLs client ET les lanceurs** en même temps. La vraie opportunité n'est pas
> de **déménager le runtime**, mais de **supprimer le désordre et consolider le
> non-runtime**. → Je propose une approche **en 2 voies** (§4).

---

## 1. Cartographie de l'arborescence actuelle 🟦

### 1.1 Racine (`HabboretroV14/`)
| Élément | Taille | Suivi Git ? | Nature |
|---|---|---|---|
| `Server/` | **797 Mo** | partiel | Racine web + Kepler + client (voir 1.2) |
| `MariaDB/` | **484 Mo** | ❌ ignoré | **Données LIVE de la base** — ne pas toucher |
| `tools/` | **221 Mo** | ❌ ignoré | Binaires dev (Elias, ProjectorRays, FFDec) |
| `BasiliskPortable[Browser]/` | **208 Mo** | ❌ non suivi | Navigateur portable de **test du client Flash** |
| `Document Officiel/` | 13 Mo | ❌ non suivi | PDF de référence (Game Orientation, Ban Chart…) |
| `_backups_refonte/` | 4,7 Mo | ❌ ignoré | Sauvegardes ponctuelles de la refonte (dumps, lanceurs, bg) |
| `_archive/` | 4,1 Mo | ✅ **suivi** | Anciens `.bat`, `dev_sources/` (sources Java Kepler), `*_bak` |
| `_sakura_fix/` | 2,8 Mo | ❌ non suivi | Dossier de **travail** d'un correctif meuble (Sakura) |
| `_backups/` | 2,6 Mo | ❌ ignoré | Dumps SQL + snapshots datés |
| `_crossfade_prep/` | 2,4 Mo | ❌ non suivi | Dossier de **travail** d'un correctif meuble (Crossfade) |
| `_backups_HabboV14/` | 684 Ko | ❌ ignoré | 1 vieux dump SQL |
| `scripts/` | 260 Ko | ✅ suivi | `pack.ps1` (lanceur) + 5 `.bak` + 2 outils trax PHP |
| `_runtime/` | 13 Ko | ❌ ignoré | État bouton « Redémarrer Kepler » (restart_kepler.json, logs) |
| `tests/` | 8 Ko | ✅ suivi | **1 seul test** : `sanitize_html_test.php` |
| Docs `.md`/`.txt` racine | — | ✅ suivi | `README`, `LISEZMOI.txt`, `DEV_WORKFLOW`, `LANCEURS`, `BASCULE_V2`, `AUDIT_*`, + les 2 dossiers de cette phase |
| `*.bat`, `Habbo V14.url` | — | ✅ suivi | Lanceurs START/STOP + raccourci |

### 1.2 `Server/www/` (racine web) 🟦
| Élément | Taille | Nature |
|---|---|---|
| `c_images/` | **523 Mo** | Images client (ignoré Git) — **servi au client** |
| `dcr/` | 71 Mo | **Casts client** `.cct` (14.1_b8) — **servi au client** (partiel suivi) |
| `web-gallery/` | 53 Mo | Galerie (ignoré, sauf `v2/images/bg_patterns/` versionné) |
| `c_imagestest/` | 18 Mo | **Copie de test** de `c_images` (ignoré) — **doublon potentiel** |
| `lib/` | 14 Mo | Dépendances serveur (ignoré) |
| `tools/` | 10 Mo | Outils web (ignoré) |
| `admin/` | 5,8 Mo | **L'administration** (voir dossier refonte admin) |
| `public/` | 4,7 Mo | `css/`, `hk/`, `images/`, `avatargenerate/` |
| `cache/` | 2 Mo | Cache (figuredata…) |
| `v2/` | 578 Ko | **LE SITE PUBLIC LIVE** (+ 2 `.bak`) |
| `avatar/` + `avatar.php` | 134 Ko | Imageur d'avatars (Minerva) |
| `_migrations/` | 108 Ko | **Migrations SQL versionnées** (suivi — exception .gitignore) |
| `inc/` | 76 Ko | Includes partagés (conversations, security…) |
| `gamedata/` | 44 Ko | `figuredata.txt` etc. (copie serveur) |
| `gradle/` + `gradlew` + `Dockerfile` + `compose.yml` | — | **Build/déploiement Kepler** |
| `kepler.jar` | 1,24 Mo | **Serveur de jeu ACTIF** |
| `index.php` | — | Ancienne V1 (rollback) |
| Logs : `error.log` (144 Ko), `server.log` (636 Ko), `_emu_err.log`, `_emu_packets.log` | — | **À ranger** (ignoré Git via `*.log`) |

### 1.3 Le désordre quantifié 🟦
- **20 `kepler.jar.bak_*`** (~24 Mo) + **13 `kepler.jar.*_staged`** (~16 Mo) = **33 copies
  du serveur** (~40 Mo) dans la racine web.
- **34 fichiers `.bak*`** sous `Server/www` (dont 8 `admin/index.php.bak_*`, 2 `avatar.php`).
- **5 `pack.ps1.bak_*`** dans `scripts/`, **2 `v2/index.php.bak_*`**.
- **7 dossiers racine** de sauvegarde/archive/travail (`_archive`, `_backups`,
  `_backups_HabboV14`, `_backups_refonte`, `_crossfade_prep`, `_sakura_fix`, `_runtime`).
- **Noms à risque** : `Document Officiel/` (espace), `BasiliskPortable[Browser]/`
  (crochets — fragiles pour certains outils/scripts).

> **Bonne nouvelle** : le `.gitignore` 🟦 est déjà soigné — il exclut `MariaDB/`, `*.log`,
> `*.bak*`, `kepler.jar.bak_*`, `_backups*/`, `tools/`, gros médias. **La majorité du
> désordre n'est donc PAS dans Git** : le nettoyer n'affecte pas le dépôt.
> **Exception** : les `kepler.jar.*_staged` **ne matchent aucun motif** → ils apparaissent
> en « non suivis » (bruit dans `git status`).

---

## 2. Dossiers & fichiers indispensables (à ne jamais déplacer sans plan lourd) 🟦

| Indispensable | Pourquoi |
|---|---|
| `Server/www/` (racine) | Racine web de la vhost Laragon |
| `Server/www/v2/` | **Site public LIVE** |
| `Server/www/admin/` | Administration LIVE |
| `Server/www/dcr/`, `c_images/`, `web-gallery/`, `avatar*`, `boo.gif`, `crossdomain.xml` | **Ressources servies au client** (URLs figées) |
| `Server/www/kepler.jar`, `gradle/`, `gradlew`, `Dockerfile`, `compose.yml` | Serveur de jeu actif + build |
| `Server/www/inc/`, `cache/`, `gamedata/`, `_migrations/` | Includes, cache, données serveur, migrations versionnées |
| `MariaDB/` | **Données LIVE** |
| `scripts/pack.ps1`, `START/STOP-*.bat` | Lanceurs |
| `tools/`, `BasiliskPortable[Browser]/` | Chaîne d'outils + poste de test client |
| `.git/`, `.gitignore` | Dépôt |

---

## 3. Doublons & fichiers potentiellement inutiles 🟦

| Catégorie | Éléments | Verdict (à valider) |
|---|---|---|
| **Backups du serveur** | 20× `kepler.jar.bak_*` (~24 Mo) | Garder les **2–3 plus récents** étiquetés, **archiver** le reste. Aucun n'est dans Git. |
| **JAR « staged »** | 13× `kepler.jar.*_staged` (~16 Mo) | Ce sont des **candidats de build** déjà appliqués ou abandonnés. À **archiver/supprimer** après confirmation du JAR vivant. **Non suivis** → à ajouter au `.gitignore`. |
| **Backups de code** | 8× `admin/index.php.bak_*`, 2× `avatar.php.bak_*`, 2× `v2/index.php.bak_*`, 5× `pack.ps1.bak_*` | Git garde déjà l'historique → **archivables**. |
| **Logs** | `error.log`, `server.log`, `_emu_err.log`, `_emu_packets.log` | **Déplacer dans `logs/`** (déjà ignorés). |
| **Copie de test d'images** | `Server/www/c_imagestest/` (18 Mo) | Vérifier si encore utilisée (référencée dans le code ?) avant d'archiver — **doublon probable** de `c_images/`. |
| **Dossiers de travail terminés** | `_crossfade_prep/`, `_sakura_fix/` | Les correctifs Sakura/Crossfade sont **déployés** (commits `deab59b`, mémoire). Procédures à **garder dans `docs/`**, binaires de travail à **archiver**. |
| **Sauvegardes dispersées** | `_backups/`, `_backups_HabboV14/`, `_backups_refonte/`, `_runtime/` | **Consolider** sous un seul `backups/` (voir §4). |
| **`_archive/` (suivi Git)** | `*.bat`, `dev_sources/` (sources Java), `*_bak` | `dev_sources/` (sources Kepler) = **à garder** (référence) ; le reste à trier. |
| **Fichiers d'exemple** | `_archive/Example1.jpg`, `Example2.png` | Probablement supprimables (à confirmer). |

> **Rien n'est confirmé « inutile » sans vérif de dépendance.** Chaque ligne ci-dessus
> demande un contrôle (grep des chemins dans le code) **avant** décision.

---

## 4. Architecture cible proposée (approche 2 voies)

### Voie A — Nettoyage & consolidation **sans toucher au runtime** (recommandé, faible risque)
On **ne déplace ni le site, ni le client, ni Kepler, ni MariaDB**. On range **autour**.

```
HabboretroV14/
├── Server/                      ← INCHANGÉ (racine web + Kepler + client)  ⚠️ runtime
├── MariaDB/                     ← INCHANGÉ (données LIVE)                    ⚠️ runtime
├── tools/                       ← INCHANGÉ (binaires dev)
├── test-client/                 ← (renommé depuis « BasiliskPortable[Browser] », nom sans crochets)
│
├── docs/                        ← NOUVEAU — toute la doc regroupée
│   ├── README.md, DEV_WORKFLOW.md, LANCEURS.md, BASCULE_V2.md, LISEZMOI.txt
│   ├── audits/                  ← AUDIT_*.md + les 2 dossiers de cette phase
│   ├── procedures/              ← _crossfade_prep/*.md, _sakura_fix/PROCEDURE.md
│   └── reference/               ← « Document Officiel/ » (PDF)
│
├── backups/                     ← NOUVEAU — tout le backup regroupé (ignoré Git)
│   ├── db/                      ← _backups*/*.sql, _backups_HabboV14/*
│   ├── jars/                    ← kepler.jar.bak_* + *_staged archivés
│   ├── code/                    ← *.bak de index.php/avatar.php/pack.ps1/v2
│   └── refonte/                 ← _backups_refonte/*
│
├── archive/                     ← NOUVEAU — conservé pour référence (suivi Git sélectif)
│   ├── dev_sources/             ← (depuis _archive/, sources Java Kepler)
│   └── legacy/                  ← anciens .bat, *_bak triés de _archive/
│
├── scripts/                     ← lanceurs/outils (pack.ps1, trax_*.php) — .bak archivés
├── tests/                       ← tests (démarrer avec sanitize_html_test.php)
├── logs/                        ← NOUVEAU — error.log, server.log, _emu_* (ignoré Git)
├── START-/STOP-*.bat, Habbo V14.url   ← INCHANGÉ (racine, lanceurs)
└── .git/ .gitignore
```

**Gains** : `git status` propre, un seul endroit pour docs/backups/archive, fin de
l'ambiguïté « quel JAR est vivant », zéro risque runtime.

### Voie B — Restructuration **du runtime** façon `public/server/client/` (ambitieux, à différer)
L'architecture « idéale » demandée (`public/ admin/ server/ client/ database/ …`) **exige**,
pour ne rien casser :
1. **Reconfigurer la vhost Laragon** (nouveau DocumentRoot = `public/`).
2. **Rebaser toutes les URLs client** (`dcr/`, `c_images/`, `web-gallery/`) + `crossdomain.xml`
   + `external_texts` + chemins dans le client `.cct` → **très risqué** (le client charge en
   dur depuis des chemins précis).
3. **Réécrire les lanceurs** (`pack.ps1`, `.bat`) pour le nouveau home Kepler + chemin MariaDB.
4. **Rejouer tout le test** (site, admin, connexion jeu, chargement salles, catalogue).

> **Recommandation** : faire **la Voie A maintenant** (90 % du bénéfice « pro », ~0 risque).
> **Réserver la Voie B** à un chantier dédié ultérieur, seulement si le besoin le justifie,
> avec reconfig vhost + rebase client + retest complet. **Ne pas lancer A et B ensemble.**

---

## 5. Tableau des déplacements envisagés (Voie A) — *proposition, non exécutée*

| Ancien chemin | Nouveau chemin | Dépendances à vérifier avant |
|---|---|---|
| `AUDIT_*.md`, `DEV_WORKFLOW.md`, `LANCEURS.md`, `BASCULE_V2.md`, `LISEZMOI.txt` | `docs/` (+ `docs/audits/`) | Liens relatifs entre docs ; `README.md` qui y pointe |
| `Document Officiel/` | `docs/reference/` | Aucun code ne les référence (à confirmer) |
| `_crossfade_prep/*.md`, `_sakura_fix/PROCEDURE.md` | `docs/procedures/` | — |
| `_backups/`, `_backups_HabboV14/`, `_backups_refonte/` | `backups/db|refonte/` | `.gitignore` (adapter les motifs) ; aucun script ne lit ces dumps |
| `kepler.jar.bak_*`, `kepler.jar.*_staged` | `backups/jars/` | **Confirmer le JAR vivant** ; `pack.ps1` ne lit-il un `*_staged` ? (à grep) |
| `admin/index.php.bak_*`, `avatar.php.bak_*`, `v2/index.php.bak_*`, `pack.ps1.bak_*` | `backups/code/` | Aucun `require`/`include` ne vise un `.bak` (à grep) |
| `*.log` (racine www) | `logs/` | Chemins d'écriture des logs dans le code ému/admin (à grep) |
| `_runtime/` | conservé **tel quel** OU `backups/`… | ⚠️ **lu/écrit par le bouton « Redémarrer Kepler »** → **ne pas déplacer sans adapter le code** |
| `BasiliskPortable[Browser]/` | `test-client/` | Raccourcis/`.url` qui le lancent (à vérifier) |
| `_archive/dev_sources/` | `archive/dev_sources/` | C'est **suivi Git** → déplacement = refactor Git (à faire proprement) |

> ⚠️ Chaque ligne « à grep » doit être **vérifiée dans le code** avant tout déplacement.
> Priorité basse / à ne pas déplacer tant que non prouvé sûr : `_runtime/` (runtime actif).

---

## 6. Suppressions envisagées + justification — *rien ne sera supprimé sans GO*

| Candidat | Justification | Conséquence si supprimé | Reco |
|---|---|---|---|
| `kepler.jar.bak_*` anciens (garder 2–3) | Git + `backups/` gardent l'historique ; ~24 Mo | Perte d'un rollback binaire rapide | **Archiver** d'abord, supprimer plus tard |
| `kepler.jar.*_staged` déjà appliqués | Candidats de build obsolètes | Aucune (le vivant = `kepler.jar`) | Archiver puis supprimer après confirmation |
| `*.bak*` de code | Historique dans Git | Aucune | Archiver puis supprimer |
| `c_imagestest/` (18 Mo) | Copie de test probable | Casse un éventuel outil de test d'images | **Vérifier l'usage** avant |
| `Example1.jpg` / `Example2.png` (`_archive/`) | Exemples sans usage apparent | Aucune | Supprimer après confirmation |
| Logs volumineux (`server.log` 636 Ko…) | Régénérés par le runtime | Perte d'historique de debug | **Archiver**, laisser le runtime recréer |

> **Règle d'or** : d'abord **archiver** (déplacer vers `backups/`), **puis** supprimer plus
> tard une fois la stabilité confirmée. Jamais de suppression directe en première passe.

---

## 7. Dépendances & risques de réorganisation 🟦

- **Runtime vivant** : site (`v2/`), client (`dcr/`,`c_images/`), Kepler (`kepler.jar`),
  base (`MariaDB/`) = **ne pas déplacer** en Voie A.
- **`_runtime/`** est **écrit par l'admin** (bouton Redémarrer) → déplacement interdit sans
  patch code.
- **`.gitignore`** : certains motifs visent des chemins précis (`/_backups/`,
  `kepler.jar.bak_*`) → **à adapter** si on consolide dans `backups/`, sinon des fichiers
  sensibles (dumps avec hash) pourraient redevenir suivis. **Point de vigilance sécurité.**
- **`_archive/` est suivi Git** → tout déplacement est un vrai changement de dépôt
  (à committer proprement, pas un simple `mv`).
- **Noms avec espace/crochets** (`Document Officiel/`, `BasiliskPortable[Browser]/`) :
  renommer **améliore** la robustesse des scripts, mais tout raccourci/`.url` les visant
  doit être mis à jour.
- **Coordination avec la refonte admin** : la refonte va **modulariser `admin/`**
  (`REFONTE_ADMIN_DOSSIER.md` §9). → **Ne pas réorganiser `admin/` ici** : laisser la
  refonte admin le faire, sous peine de **deux architectures concurrentes**. Ce dossier-ci
  range **tout sauf `Server/www/admin/` et le runtime**.

---

## 8. Plan de sauvegarde & retour arrière (avant toute réorg)

1. **Dump base LIVE** : `mysqldump` complet horodaté → `backups/db/` (hors Git).
2. **Copie intégrale du dépôt** (ou `git bundle` + copie des dossiers ignorés runtime).
3. **Commit « point zéro »** sur une branche `chore/reorg-phase1` (arbre propre d'abord).
4. **Table de correspondance** ancien→nouveau chemin (le §5) conservée dans `docs/`.
5. **Rollback** : comme tout se fait **par déplacement** (pas de suppression), le retour =
   déplacement inverse via la table §5 ; restauration base depuis le dump si besoin.
6. **Jamais sur LIVE o2switch/prod** : Yoann déploie manuellement, donc la réorg reste
   **locale** jusqu'à validation complète.

---

## 9. Plan de vérification après réorganisation

Après la Voie A, vérifier **dans cet ordre** :
1. **Lanceurs** : `START-HABBORETROV14.bat` démarre MariaDB + Kepler + web ; `STOP` arrête.
2. **Site public** : `http://habboretrov14.test/` charge la V2 (DirectoryIndex intact).
3. **Admin** : connexion rang 7, chaque groupe de pages s'affiche.
4. **Jeu** : connexion client, **chargement d'une salle** (preuve que `dcr/`/`c_images/`
   répondent), catalogue, apparence.
5. **Bouton « Redémarrer Kepler »** de l'admin (preuve que `_runtime/` répond).
6. **`git status` propre** (plus de `*_staged` non suivis) + **aucun dump avec hash
   redevenu suivi** (contrôle `.gitignore`).
7. **Migrations** : `_migrations/` toujours au bon endroit (versionné).

---

## 10. Documentation de la future architecture

Un fichier **`docs/ARCHITECTURE.md`** (à créer lors de l'exécution) décrira :
- Le rôle de chaque dossier de 1er niveau (runtime vs dev vs docs vs backups vs archive).
- **Où vit le site** (`Server/www/v2/`), **l'admin**, **le client**, **Kepler**, **la base**.
- La règle « runtime = on ne déplace pas », « backups/archive = jamais dans le code ».
- La convention de nommage (pas d'espace/crochets ; `.bak` interdits dans l'arbre vivant →
  `backups/`).
- Le lien avec `REFONTE_ADMIN_DOSSIER.md` pour la partie `admin/`.

---

## Synthèse & décisions attendues (GO explicite)

**Ce que je recommande** :
- ✅ **Voie A maintenant** (nettoyage + consolidation hors runtime) — faible risque, fort
  gain de lisibilité.
- 🕒 **Voie B plus tard** (déménagement runtime `public/server/client/`) — seulement en
  chantier dédié, avec reconfig vhost + rebase client + retest complet.
- 🔗 **Coordination** : la refonte admin s'occupe de `Server/www/admin/` (§9 de son dossier) ;
  ce dossier-ci range **tout le reste**. On ne lance pas les deux chantiers runtime en même
  temps.

**À trancher avant de commencer** :
- [ ] Valider la **Voie A** (ranger docs/backups/archive/logs, sans toucher au runtime).
- [ ] Confirmer **le JAR vivant** pour archiver les 33 autres copies.
- [ ] Autoriser les **renommages de noms à risque** (`Document Officiel/`,
      `BasiliskPortable[Browser]/`).
- [ ] Reporter **la Voie B** à un chantier séparé.
- [ ] Ordre global : **catalogue2 fusionné → réorg Voie A → refonte admin par lots**.

*Aucun fichier n'a été déplacé, renommé ou supprimé. Ce document est une proposition.*
