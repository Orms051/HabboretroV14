# BUILD — Présence « joueurs en ligne » (Kepler)

Documentation de reconstruction du correctif Java **présence en ligne**
(`online_players`) et de sa configuration. Ce correctif alimente, côté serveur
Kepler, la table lue par le PHP (page admin `?p=online`, bloc Communauté,
compteurs du site).

> ⚠️ Ce document ne contient **aucun secret** (pas de mot de passe ni
> d'identifiant). Les identifiants de base restent dans `server.ini` (non versionné).

---

## 1. Configuration `instance.id`

La présence en ligne a besoin d'un identifiant d'instance **stable**, défini dans
la section `[Server]` de `server.ini` (fichier **non versionné**, git-ignoré) :

```ini
[Server]
server.bind=0.0.0.0
server.port=12321
instance.id=live
```

- **Rôle** : isole les présences lorsque plusieurs instances Kepler partagent la
  même base (`online_players.instance_id`). Chaque instance n'écrit/purge que ses
  propres lignes, jamais celles d'une autre.
- **Valeur actuellement utilisée** : `live`.
- **Validation** : l'id doit correspondre à l'expression régulière
  `^[A-Za-z0-9._-]{1,32}$` (1 à 32 caractères alphanumériques, point, tiret,
  underscore). Pas de troncature silencieuse.
- **Comportement fail-safe** : si `instance.id` est **absent ou invalide**, la
  fonctionnalité est **DÉSACTIVÉE** (log d'erreur explicite) et toutes les
  méthodes du DAO deviennent des no-op. Le jeu continue normalement ; seule la
  table `online_players` n'est plus alimentée. Idem si la table est indisponible.

---

## 2. Dépendances & cible de compilation

- **Cible bytecode : Java 21** (`--release 21`). Le JAR actif est compilé en
  version de classe **65 (Java 21)**. Un JDK **21 ou supérieur** convient
  (le poste actuel dispose de **JDK 25**, qui supporte `--release 21`).
- **Classpath de compilation** = le JAR actif + les bibliothèques du serveur :
  - `Server/www/kepler.jar` (**git-ignoré**)
  - `Server/www/lib/*.jar` (**git-ignoré**, 18 dépendances : HikariCP,
    mariadb-java-client, netty, slf4j, spring-security-crypto, bcprov…)
- Ces deux éléments étant git-ignorés, ils **doivent être présents localement**
  (ils ne sont pas fournis par le dépôt — voir §7, limites de reproductibilité).

---

## 3. Classes Java concernées (3)

| Fichier source (dans le dépôt) | Rôle |
|---|---|
| `_archive/dev_sources/Kepler-Server/src/main/java/org/alexdev/kepler/dao/mysql/OnlinePlayerDao.java` | DAO présence (init/add/remove/heartbeat/reconcile) |
| `_archive/dev_sources/Kepler-Server/src/main/java/org/alexdev/kepler/Kepler.java` | `OnlinePlayerDao.init()` + scheduler 60 s au démarrage |
| `_archive/dev_sources/Kepler-Server/src/main/java/org/alexdev/kepler/game/player/Player.java` | `add()` au login, `remove()` au dispose |

---

## 4. Procédure de reconstruction par **overlay** (sans toucher au JAR actif)

Le JAR actif n'est **jamais** recompilé en entier (voir §7). On recompile
**uniquement les 3 classes** et on les superpose (`jar uf`) dans une **copie**
du JAR actif. Le JAR actif n'est modifié qu'au moment du swap volontaire.

Depuis `Server/www/` (adapter les chemins). Exemple PowerShell :

```powershell
$JDK  = "C:\Program Files\Java\jdk-25.0.2\bin"      # JDK 21+ (ici 25)
$SRC  = "..\..\_archive\dev_sources\Kepler-Server\src\main\java"
$OUT  = "$env:TEMP\kepler-build"                    # dossier de staging neuf
Remove-Item $OUT -Recurse -Force -ErrorAction SilentlyContinue
New-Item -ItemType Directory -Force $OUT | Out-Null

# 1) Compiler SEULEMENT les 3 classes contre le JAR actif + lib/
& "$JDK\javac.exe" --release 21 -encoding UTF-8 `
  -cp "kepler.jar;lib/*" -d $OUT `
  "$SRC\org\alexdev\kepler\dao\mysql\OnlinePlayerDao.java" `
  "$SRC\org\alexdev\kepler\Kepler.java" `
  "$SRC\org\alexdev\kepler\game\player\Player.java"

# 2) Copier le JAR actif, puis superposer les 3 .class (overlay) dans la COPIE
Copy-Item kepler.jar kepler.new.jar
& "$JDK\jar.exe" uf kepler.new.jar -C $OUT `
  "org/alexdev/kepler/dao/mysql/OnlinePlayerDao.class" `
  "org/alexdev/kepler/Kepler.class" `
  "org/alexdev/kepler/game/player/Player.class"
# (inclure aussi les classes internes éventuelles org/.../Kepler$*.class si présentes)

# 3) Contrôle : seules les 3 entrées doivent différer, manifeste identique
```

Le swap effectif (remplacement de `kepler.jar` par `kepler.new.jar` puis
redémarrage via `run.bat`) est une **opération séparée et volontaire**, hors de
cette procédure de build.

---

## 5. Contrôles SHA-256 (avant / après)

Toujours relever l'empreinte **avant** le swap (pour pouvoir revenir en arrière)
et **après** (pour prouver ce qui tourne) :

```powershell
Get-FileHash .\kepler.jar     -Algorithm SHA256   # AVANT swap (= rollback)
Get-FileHash .\kepler.new.jar -Algorithm SHA256   # artefact à installer
# ... swap ...
Get-FileHash .\kepler.jar     -Algorithm SHA256   # APRÈS swap (doit == new.jar)
```

### Empreintes connues (2026-11-29)

| JAR | SHA-256 | Taille |
|---|---|---|
| **Actif / déployé** (= overlay présence) | `7D1047A99FBCFEE092F1E77636ADE23F81B2AA84BBC909DCB065D0A870BE5017` | 1 139 661 o |
| **Rollback** (JAR actif AVANT présence) | `A67DA05E831D719A4F945D23C0027742B778D1911E36D3F7417A07B3915DB08D` | 1 135 658 o |

Ces deux JAR sont conservés hors dépôt sur `F:\Backups\HabboretroV14\`
(`kepler-overlay-online-players-2026-11-29.jar` = actif ;
`kepler-ACTIF-avant-online-2026-11-29.jar` = rollback).

---

## 6. Base de données

### Table `online_players`

```sql
CREATE TABLE online_players (
  instance_id VARCHAR(32) NOT NULL,   -- config instance.id
  user_id     INT         NOT NULL,   -- = users.id
  since       BIGINT      NOT NULL,   -- unix : heure de connexion (préservée)
  updated_at  BIGINT      NOT NULL,   -- unix : dernier heartbeat (filtre now-180)
  PRIMARY KEY (instance_id, user_id),
  KEY k_updated (updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

- `since`/`updated_at` sont des **secondes Unix**.
- Lecture PHP : « en ligne » = `updated_at >= UNIX_TIMESTAMP() - 180` (filtre
  anti-fantôme), dédoublonné par `user_id`.

### Migration `Server/www/_migrations/2026-11-29_online_players.sql`

- **Rôle** : créer la table sur une base qui ne l'a pas encore.
- **Idempotente** (`CREATE TABLE IF NOT EXISTS`) et **additive** (ne touche à
  aucune table existante) → ré-exécutable sans effet.
- **Nécessaire uniquement** sur une base **dépourvue** de la table (ex. première
  mise en production). Le DAO possède un `ensureTable()` de secours au schéma
  **identique**, mais la migration reste la référence à jouer **une seule fois**
  (phpMyAdmin en prod), jamais automatiquement.

---

## 7. Limites de reproductibilité

⚠️ Le **build Gradle complet n'est PAS reproductible à partir du seul dépôt** :

- `Server/www/lib/` (dépendances) et `Server/www/kepler.jar` (JAR de base) sont
  **git-ignorés** → absents du dépôt.
- L'arborescence `_archive/dev_sources/Kepler-Server/` est un **instantané
  incomplet** : certaines classes nécessaires à une compilation complète sont
  absentes (p. ex. `FuserightsDao` et plusieurs classes de commandes).
- Aucun wrapper `gradlew` n'est présent et aucune installation Gradle n'est
  garantie sur le poste.

En conséquence, **seule la reconstruction par overlay des 3 classes** (§4) est
opérationnelle, et uniquement sur un poste disposant du JAR actif + `lib/`.
L'artefact compilé exact reste par ailleurs récupérable via les sauvegardes `F:`
(§5). **Ne pas présenter le build complet comme reproductible.**
