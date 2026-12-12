# Ghid: GitChronicle public pe Vercel (gratuit, fără card), pas cu pas

Ce obții: o copie **statică** a site-ului, mereu pornită, pe Vercel (planul Hobby). Ea arată depozitele procesate de calculatorul tău (toate paginile, video-urile, slide-urile, descărcările) și primește cereri prin formular. Vercel nu rulează Laravel, deci:

- o **cerere** devine un *Issue* într-un depozit GitHub **privat** al tău; GitHub îți trimite singur e-mail pentru fiecare issue nou;
- **calculatorul tău** este singurul care lucrează: când e pornit, preia cererile, procesează depozitul, exportă site-ul static, îl publică pe Vercel și îi scrie solicitantului prin Gmail-ul tău.

Serverul public pe Oracle (docs/gazduire-oracle.md) rămâne o a doua variantă; se alege cu `PUBLIC_TARGET` (`server` sau `vercel`). Folosește una singură odată.

Durată: aproximativ 30 de minute, o singură dată (A–E), apoi prima publicare (F).

## 0. Varianta fără niciun token (implicită, `STATIC_REQUESTS_VIA=issue`)

Dacă nu vrei tokenuri, sari peste A, B și D. Așa e configurat acum:

- **Formularul** de pe site verifică linkul și deschide pe GitHub un issue **precompletat** în depozitul public al proiectului (`GITHUB_REQUESTS_REPO`), după șablonul `.github/ISSUE_TEMPLATE/request.yml`. Solicitantul apasă „Submit new issue” cu contul lui GitHub (gratuit). E nevoie de cont GitHub, dar nu de e-mail și nu de niciun secret pe Vercel.
- **Tu** primești e-mail de la GitHub pentru fiecare issue nou (ești proprietarul depozitului).
- **Calculatorul tău** citește issue-urile cu `gh` (GitHub CLI, deja logat: `gh auth status`), deci `GITHUB_REQUESTS_TOKEN` poate rămâne gol. Dacă depozitul cerut există deja și GitHub are commit-uri noi, întâi face **update-ul incremental**, apoi publică.
- **Publicarea** pe Vercel merge cu login-ul CLI-ului (`npx vercel login`, o dată) și cu proiectul legat în `storage/app/static-site/.vercel/project.json` (`npx vercel link`, o dată), deci nici `VERCEL_TOKEN` nu e necesar.
- **Solicitantul** primește e-mail de la GitHub când calculatorul comentează linkul publicat pe issue-ul lui; issue-ul se închide singur.
- **Limite**: cel mult `REQUESTS_PER_DAY` cereri pe zi și `REQUESTS_PER_EMAIL_PER_DAY` pe cont GitHub; restul așteaptă până a doua zi (primesc un comentariu).

Liniile din `.env` pentru varianta asta (fără secrete):

```
GITCHRONICLE_ROLE=worker
PUBLIC_TARGET=vercel
GITHUB_REQUESTS_REPO=utilizator/depozit-public
VERCEL_SITE_URL=https://adresa-ta.vercel.app
```

**Pornire automată la deschiderea calculatorului:** `bash scripts/worker-autostart.sh install` pune `scripts/worker.sh` ca serviciu systemd al utilizatorului; pornește la fiecare login și ține pornite cozile și scheduler-ul (cererile se verifică la 5 minute). Cât timp rulezi `composer run dev` sau `composer run demo`, se dă la o parte, ca munca să nu se facă de două ori. Oprire definitivă: `bash scripts/worker-autostart.sh uninstall`; stare: `... status`; jurnale: `storage/logs/worker-*.log`.

Varianta cu formular fără cont GitHub (e-mailul solicitantului, funcția Vercel și tokenul) rămâne descrisă mai jos: `STATIC_REQUESTS_VIA=function` și pașii A–E.

---

## A. Depozitul privat pentru cereri

1. GitHub → **+** (sus, dreapta) → **New repository**.
2. **Repository name**: `gitchronicle-requests`; **Private**; nu bifa nimic altceva → **Create repository**.
3. Notează numele complet, de forma `utilizator/gitchronicle-requests` (îl vom numi `REPO`).
4. Ca să primești e-mail la fiecare cerere: pe pagina depozitului, **Watch → All Activity**; în **Settings → Notifications** (contul tău), la *Watching*, bifează **Email**.

Etichetele (`request`, `received`, `claimed`, `processing`, `published`, `failed`) le creează calculatorul la prima rulare.

## B. Tokenul GitHub (fine-grained, doar pentru acel depozit)

GitHub → avatar → **Settings → Developer settings → Personal access tokens → Fine-grained tokens → Generate new token**:

| Câmp | Valoare |
|---|---|
| Token name | `gitchronicle-requests` |
| Expiration | o dată de peste un an (notează-ți-o: atunci faci altul) |
| Resource owner | contul tău |
| Repository access | **Only select repositories** → `gitchronicle-requests` |
| Permissions → Repository permissions | **Issues: Read and write** (Metadata: Read-only se adaugă singur) |

**Generate token** și copiază-l imediat (GitHub nu ți-l mai arată). Îl vom numi `TOKEN_GITHUB`. Cu el, funcția Vercel poate citi și depozitele **publice** cerute (verifică dacă există și cât de mari sunt), dar nu poate atinge nimic altceva din contul tău. Poți face două tokenuri identice (unul pentru Vercel, unul pentru calculator), ca să le poți revoca separat.

## C. Contul și proiectul Vercel

1. <https://vercel.com/signup> → **Continue with GitHub** → planul **Hobby** (gratuit, fără card) → un nume pentru echipa personală.
2. **Tokenul de deploy**: avatar → **Account Settings → Tokens** → **Create Token**: nume `gitchronicle-deploy`, *Scope* = echipa ta Hobby, *Expiration* = 1 an → **Create** și copiază-l (`TOKEN_VERCEL`).
3. **Proiectul**, din terminal, în folderul aplicației (o singură dată, cu întrebări):

   ```bash
   mkdir -p storage/app/static-site && cd storage/app/static-site
   npx vercel@latest link --token TOKEN_VERCEL
   # Set up? → Y   ·   scope → echipa ta   ·   Link to existing project? → N   ·   name → gitchronicle
   cat .vercel/project.json     # aici sunt orgId și projectId
   ```

4. **Adresa publică**: în Vercel, proiectul `gitchronicle` → **Settings → Domains**: domeniul de producție, de forma `https://gitchronicle.vercel.app` (dacă numele e luat, Vercel adaugă un sufix). Acesta e **linkul pentru profesor**. Nu da adresele lungi ale fiecărui deploy (`gitchronicle-abc123-….vercel.app`): pe Hobby ele cer autentificare Vercel.

## D. Variabilele de mediu din Vercel

Proiectul → **Settings → Environment Variables**, mediul **Production**, câte una:

| Nume | Valoare |
|---|---|
| `GITHUB_REQUESTS_TOKEN` | `TOKEN_GITHUB` |
| `GITHUB_REQUESTS_REPO` | `REPO` (de forma `utilizator/gitchronicle-requests`) |
| `IP_HASH_SALT` | un șir lung aleatoriu: `openssl rand -hex 32` |
| `REQUESTS_PER_DAY` | `5` (opțional; tot site-ul, pe zi) |
| `REQUESTS_PER_EMAIL_PER_DAY` | `2` (opțional) |
| `REQUESTS_PER_IP_PER_DAY` | `2` (opțional) |
| `REQUEST_MAX_REPO_MB` | `300` (opțional) |

Funcția păstrează în issue doar: depozitul, adresa de e-mail, nota, limba, un token de stare aleatoriu, un *hash* cu sare al IP-ului și ora. Nimic altceva de la vizitator. O variabilă schimbată intră în vigoare la următorul deploy (pasul F o face).

## E. Liniile din `.env` de pe calculatorul tău

Doar numele; valorile le scrii tu (vezi și `.env.example`):

```
GITCHRONICLE_ROLE=worker
PUBLIC_TARGET=vercel
GITHUB_REQUESTS_REPO=
GITHUB_REQUESTS_TOKEN=
VERCEL_TOKEN=
VERCEL_ORG_ID=            # orgId din .vercel/project.json
VERCEL_PROJECT_ID=        # projectId din același fișier
VERCEL_SITE_URL=          # adresa de la C.4, pentru linkurile din mailuri
MAIL_MAILER=smtp
MAIL_HOST=smtp.gmail.com
MAIL_PORT=587
MAIL_USERNAME=            # adresa ta Gmail
MAIL_PASSWORD=            # parola de aplicație Gmail (Cont Google → Securitate → Parole pentru aplicații)
MAIL_FROM_ADDRESS=
MAIL_OWNER_ADDRESS=       # unde primești tu mailul „Publicat: …” / „Eșuat: …”
```

Apoi `php artisan config:clear`. Parola Gmail și tokenurile stau **doar** pe calculatorul tău (și tokenul GitHub, în plus, în Vercel).

## F. Prima publicare

```bash
php artisan public:push --all      # = static:export --all, apoi static:deploy
php artisan public:status          # ce e publicat, ce așteaptă, ce nu e încă urcat
```

`static:export` scrie site-ul în `storage/app/static-site/.vercel/output` și la final spune **mărimea site-ului** și **cel mai mare fișier**. `static:deploy` spune cât s-a schimbat de la ultimul deploy: se urcă doar fișierele noi sau schimbate. Dacă s-au schimbat peste 100 MB (de obicei doar prima dată, din cauza video-urilor), publică pe rând: `php artisan public:push utilizator/depozit`.

Paginile unui depozit au adresa de pe GitHub: `/repositories/proprietar/nume` (de exemplu `/repositories/heygen-com/hyperframes/timeline`), ca în aplicație. Adresele vechi, cu număr (`/repositories/3/…`), duc cu redirect 301 la pagina nouă: regulile sunt scrise în `config.json` la fiecare export, iar folderele vechi cu număr se șterg singure. Primul export după schimbare scrie din nou toate depozitele.

Un depozit nou ajunge pe site singur, când rezolvă o cerere; unul procesat de tine direct îl publici cu `php artisan public:push utilizator/depozit`.

## G. Cum vezi cererile

- **E-mail de la GitHub** pentru fiecare issue nou din `gitchronicle-requests` (titlul e `proprietar/nume`).
- În tab-ul **Issues** al depozitului: eticheta spune starea (`received` → `claimed` → `processing` → `published` | `failed`); calculatorul comentează când preia cererea, din oră în oră cât lucrează, și la final linkul public sau motivul eșecului, apoi închide issue-ul.
- Solicitantul are o pagină de stare (`/request/?id=…&token=…`) și primește un e-mail când depozitul e gata sau a eșuat.

## H. Când calculatorul e oprit

Site-ul merge normal (e static). Cererile noi rămân `received`, iar pagina de stare spune că se așteaptă calculatorul. La pornire, `composer run dev` rulează imediat `public:pull`, apoi la fiecare 5 minute. Dacă o cerere a rămas `claimed`/`processing` fără niciun comentariu de la calculator de 6 ore (de exemplu baza de date locală a fost refăcută), calculatorul o ia înapoi singur și o reia.

## I. Costuri și limite

**Cost: zero.** Vercel Hobby e gratuit și fără card; GitHub (depozit privat, issues, API) e gratuit; mailurile pleacă prin Gmail-ul tău.

Limitele Vercel Hobby verificate pe vercel.com/docs la 4 decembrie 2026, și cum se încadrează site-ul:

| Limită Hobby | Valoare | Pentru GitChronicle |
|---|---|---|
| Folosire | doar personală, necomercială | lucrarea de licență se încadrează |
| Fișiere statice încărcate prin CLI | 100 MB | fiecare fișier exportat e sub 95 MB (`STATIC_MAX_FILE_MB`); un video mai mare primește automat o codare web mai mică (FFmpeg); urcă puțin câte puțin dacă prima publicare depășește 100 MB |
| Fișiere într-un deploy CLI | 15 000 | un depozit are zeci de fișiere |
| Deploy-uri pe zi | 100 | unul pe cerere publicată |
| Transfer de date (Fast Data Transfer) | 100 GB / lună | video-urile sunt cele mai mari; pentru o demonstrație ajunge |
| Invocări de funcții | 1 000 000 / lună | doar formularul și pagina de stare (aceasta întreabă la 15 secunde) |
| CPU activ / durata unei funcții | 4 ore / lună; maximum 300 s | o cerere durează sub o secundă |

La depășire, Vercel oprește resursa până trec 30 de zile; nu apare nicio factură.

## J. Ce nu există pe copia statică

Totul se citește ca în aplicație (documentație, diagrame, istoric, video cu mini-player, descărcări, limbă, temă), dar fără server:

- asistentul răspunde doar la **întrebările sugerate** (răspunsurile sunt scrise la export, fără AI); o întrebare liberă primește mesajul că merge în aplicația live;
- fără conturi, fără „Verifică actualizări”, „Regenerează”, „Șterge”, fără pagina Descoperă; „Adaugă depozit” devine formularul de cerere;
- fără călătoria în timp și fără căutarea în istoric (lista de commituri are cele mai noi 600).

## K. Proba locală, fără cont

```bash
php artisan static:export --all
GITHUB_REQUESTS_TOKEN=… GITHUB_REQUESTS_REPO=… IP_HASH_SALT=… node deploy/vercel/dev-server.js storage/app/static-site/.vercel/output 8063
```

`dev-server.js` servește site-ul și funcțiile cu aceleași reguli ca Vercel; fără variabile, formularul răspunde „Cererile nu sunt încă deschise”.
