# Ghid: GitChronicle public pe Oracle Cloud (gratuit), pas cu pas

Ce obții: o copie publică a aplicației, cu HTTPS, pe o mașină virtuală Oracle „Always Free”. Ea doar **arată** depozitele pe care le-a procesat calculatorul tău, primește cereri prin formular și îți trimite e-mail prin Gmail. Nu clonează, nu rulează AI, nu randează video.

Sunt 4 lucruri de făcut o singură dată (A–D), apoi un deploy (E) și publicarea depozitelor (F). Durată: aproximativ 1–2 ore, din care mult e așteptare.

Fișierele din `deploy/oracle/`: `provision.sh` (pregătește serverul), `deploy.sh` (pune aplicația pe server), `env.public.example`, `make-sync-token`, `systemd/` (worker, scheduler, health check, backup), `test/run-local.sh` (testul pe un Ubuntu local).

---

## A. Cont Oracle (cardul e doar pentru verificare)

1. Deschide <https://www.oracle.com/cloud/free/> și apasă **Start for free**.
2. Completează e-mail, țară, nume. Alege **Home region** cu grijă: nu se mai schimbă și resursele Always Free se pot crea doar acolo. Alege una apropiată (de exemplu Frankfurt); dacă la pasul B apare „Out of host capacity”, încearcă alt „Availability domain” sau reia mai târziu.
3. Telefon (SMS) și un card de credit/debit „real” (nu prepaid, nu virtual de unică folosință). Oracle face o autorizare mică, apoi o anulează. Cardul nu e taxat dacă **nu** apeși „Upgrade”.
4. Contul primește 30 de zile credit de probă (300 USD). După ele, resursele **Always Free** rămân; doar ce depășește gratuitul s-ar opri.

## B. Mașina virtuală

**Cheia SSH** (pe calculatorul tău, nu pe Oracle):

```bash
ssh-keygen -t ed25519 -f ~/.ssh/oracle_gitchronicle -C "gitchronicle"   # apasă Enter la parolă sau pune una
cat ~/.ssh/oracle_gitchronicle.pub                                       # asta se copiază în Oracle
```

Console Oracle: meniul ☰ → **Compute → Instances → Create instance**.

| Câmp | Valoare |
|---|---|
| Name | `gitchronicle` |
| Image | **Change image → Ubuntu → Canonical Ubuntu 24.04** |
| Shape | **Change shape → Ampere → VM.Standard.A1.Flex**, **1 OCPU, 6 GB** (scutit; limita gratuită e 2 OCPU / 12 GB în total) |
| Networking | VCN și subnet publice create automat; **Assign a public IPv4 address** = Yes |
| SSH keys | **Paste public keys** → lipești conținutul lui `oracle_gitchronicle.pub` |
| Boot volume | lasă 50 GB (gratuit: 200 GB în total pentru toate discurile) |

Apasă **Create**. După 1–2 minute starea e „Running”; notează **Public IP address** (îl vom numi `IP`).

*De ce 1 OCPU / 6 GB?* Oracle poate recupera o instanță Always Free care, timp de 7 zile, stă sub 20 % la CPU, rețea și (pe A1) memorie. Un site mic e mereu liniștit, deci o mașină mică are șanse mai mari să rămână. Dacă totuși e recuperată: refaci mașina din acest ghid și rulezi din nou pasul F, pentru că toate datele provin de pe calculatorul tău.

## C. Porturile (Oracle are DOUĂ firewall-uri)

1. **Firewall-ul Oracle (security list)**: ☰ → **Networking → Virtual cloud networks** → rețeaua ta → **Subnets** → subnet-ul public → **Security** → lista **Default Security List** → **Add Ingress Rules**. Adaugă de două ori: Source CIDR `0.0.0.0/0`, IP Protocol `TCP`, Destination Port Range `80`; apoi la fel cu `443`. (22 e deja deschis.)
2. **Firewall-ul din mașină** (iptables/ufw): îl face `provision.sh` singur, pasul E. Nu trebuie să faci nimic aici, dar dacă site-ul nu răspunde, verifică întâi pasul 1.

## D. Nume gratuit pentru HTTPS (DuckDNS)

De ce DuckDNS și nu sslip.io: Let's Encrypt limitează la **50 de certificate pe 7 zile pentru fiecare „domeniu înregistrat”**. `duckdns.org` e în Public Suffix List, deci fiecare subdomeniu are limita lui. `sslip.io`/`nip.io` nu sunt acolo: limita ar fi comună cu toți utilizatorii lor și emiterea poate eșua când alții o consumă.

1. <https://www.duckdns.org> → autentifică-te cu contul GitHub sau Google.
2. Scrie un nume la **sub domain** (ex. `gitchronicle`) → **add domain**.
3. În câmpul **current ip** al domeniului scrie `IP` (adresa de la pasul B) → **update ip**.
4. Numele tău e `gitchronicle.duckdns.org`. Token-ul DuckDNS nu e necesar (IP-ul instanței nu se schimbă cât timp există).

Pe calculatorul tău verifică: `dig +short gitchronicle.duckdns.org` trebuie să afișeze `IP`.

## E. Prima conectare, provision, .env, primul deploy

**1. Conectare**

```bash
ssh -i ~/.ssh/oracle_gitchronicle ubuntu@IP        # prima dată răspunzi: yes
```

**2. Copiază scripturile** (în alt terminal, din folderul depozitului, pe calculatorul tău):

```bash
scp -i ~/.ssh/oracle_gitchronicle -r deploy/oracle ubuntu@IP:~/oracle
```

**3. Provision** (în ssh, ~5–10 minute):

```bash
sudo bash ~/oracle/provision.sh --domain gitchronicle.duckdns.org --email adresa.ta@gmail.com
```

El face: actualizări + actualizări de securitate automate, utilizatorul `gitchronicle`, PHP 8.5, nginx, Composer, swap, ufw (22/80/443), fail2ban, SSH doar cu cheie și fără root, certificat Let's Encrypt cu reînnoire automată, backup zilnic (ultimele 7), health check și unitățile systemd. Poți să-l rulezi iar oricând: nu șterge nimic. Dacă certificatul nu se emite, mesajul spune ce să verifici (DNS, pasul C).

*Opțional, disc separat pentru backup:* creează în Console **Storage → Block volumes → Create** (50 GB, același Availability domain ca instanța), apoi **Attach** la instanță (paravirtualized), și rulează provision cu `--block-device /dev/oracleoci/oraclevdb`. Se formatează doar dacă e gol.

**4. Verifică ieșirea SMTP** (Oracle blochează doar portul 25; Gmail folosește 587):

```bash
timeout 5 bash -c '</dev/tcp/smtp.gmail.com/587' && echo "587 deschis"
```

**5. Parola de aplicație Gmail**

1. Contul Google → **Securitate** → activează **Verificarea în doi pași** (obligatoriu; nu merge dacă folosești doar chei de securitate, un cont de școală/firmă sau Advanced Protection).
2. Deschide <https://myaccount.google.com/apppasswords>, dă un nume (ex. `GitChronicle`) → **Create**. Primești 16 caractere; le vezi o singură dată.
3. Dacă îți schimbi parola Google, parolele de aplicație se revocă: creează alta.

**6. Completează .env pe server** (nu pune parole în terminal în istoric partajat; editorul e sigur):

```bash
sudo -u gitchronicle nano /srv/gitchronicle/shared/.env
```

Completează: `MAIL_USERNAME` (adresa Gmail), `MAIL_PASSWORD` (cele 16 caractere), `MAIL_FROM_ADDRESS` (aceeași adresă), `MAIL_OWNER_ADDRESS` (unde primești cererile) și `SYNC_TOKEN`. Pentru token rulează **pe calculatorul tău** `deploy/oracle/make-sync-token`, valoarea apare o singură dată; o lipești în `.env`-ul serverului și, la pasul F, în `.env`-ul de pe calculatorul tău (nu o salva în alt fișier). Salvare: Ctrl+O, Enter, Ctrl+X.

**7. Primul deploy** (pe calculatorul tău, din depozit; necesită `git`, `node`, `npm`, `rsync`):

```bash
deploy/oracle/deploy.sh --host gitchronicle.duckdns.org --key ~/.ssh/oracle_gitchronicle
```

Construiește asseturile local, trimite codul din `master`, rulează `composer install --no-dev`, copia de siguranță dinaintea migrărilor, migrările, cache-urile, mută atomic legătura `current`, repornește worker-ul, testează `/` și `/up`, iar dacă ceva eșuează se întoarce singur la lansarea anterioară (păstrează ultimele 3). Apoi deschide `https://gitchronicle.duckdns.org`.

## F. Publică depozitele existente

Pe calculatorul tău, în `.env` (nu pe server):

```
SYNC_SERVER_URL=https://gitchronicle.duckdns.org
SYNC_TOKEN=<aceeași valoare ca pe server>
```

```bash
php artisan public:push --all
```

Încărcarea se face în bucăți de maximum 32 MB. Poți relua oricând: trimite doar ce lipsește sau s-a schimbat.

## G. Ce faci zilnic

Nimic. Site-ul public rulează singur. Când vrei ca cererile vizitatorilor să fie procesate, pornești aplicația locală (`composer run dev`) și publici rezultatul (`php artisan public:push --all`). Pentru modificări de cod: faci commit pe `master` și rulezi din nou `deploy.sh` (trimite codul commit-uit de pe `master`, nu fișierele necomise).

## H. Loguri și întreținere

```bash
ssh -i ~/.ssh/oracle_gitchronicle ubuntu@IP
sudo tail -f /srv/gitchronicle/shared/storage/logs/*.log      # aplicația
sudo journalctl -u gitchronicle-queue -f                       # worker (mailuri, importuri)
sudo tail -f /var/log/nginx/error.log                          # nginx
systemctl list-timers 'gitchronicle-*'                         # scheduler, health, backup
ls /var/backups/gitchronicle                                   # (sau /mnt/backup/gitchronicle) copiile
sudo fail2ban-client status sshd                               # IP-uri blocate
```

Restaurare dintr-o copie: `tar xzf gitchronicle-DATA.tar.gz`, apoi `database.sqlite` se pune în `/srv/gitchronicle/shared/database/` (oprește întâi `gitchronicle-queue`).
Backup-ul stă pe aceeași mașină: dacă mașina dispare, dispare și el; sursa adevărată sunt depozitele de pe calculatorul tău (pasul F).

## I. Costuri: ce poate costa bani și cum eviți

- Folosește **numai** resurse „Always Free”: o instanță A1 (maximum 2 OCPU / 12 GB în total) sau cele 2 mașini AMD Micro, discuri până la 200 GB în total, în **home region**. Resursele create în alt region sau peste limită se taxează.
- **Nu apăsa „Upgrade to Pay As You Go”** / „Upgrade account” oricât de insistent apare după perioada de probă. Fără upgrade, contul rămâne gratuit; creditul de probă expiră și atât.
- Buget de alarmă: ☰ → **Billing & Cost Management → Budgets → Create budget**: țintă lunară cu cea mai mică sumă acceptată, alertă la 1 % din valoare, pe e-mailul tău. Dacă primești alerta, ceva nu e gratuit: deschide **Cost Analysis**.
- Traficul de ieșire gratuit e 10 TB/lună, mult peste nevoile site-ului.
- Gmail: gratuit; Google limitează trimiterile (în jur de 500 pe zi), mult peste `REQUESTS_PER_DAY`.
- Oracle nu oferă suport pentru conturi doar-Always-Free.

## J. Domeniu propriu, mai târziu

1. Cumperi domeniul și creezi o înregistrare **A** către `IP`.
2. Rulezi din nou `sudo bash ~/oracle/provision.sh --domain exemplu.ro --email adresa.ta@gmail.com` (emite un certificat nou, mută nginx; certificatul DuckDNS rămâne nefolosit).
3. În `.env`-ul serverului schimbi `APP_URL` și `TRUSTED_HOSTS`, apoi `deploy.sh --host exemplu.ro` și, pe calculatorul tău, `SYNC_SERVER_URL`.

## K. Securitate: ce face scriptul și ce rămâne al tău

Făcut de scripturi: nicio parolă în fișiere sau loguri (`.env` e `0600`, în afara lansărilor, nu e servit de nginx); SSH doar cu cheie, fără root; ufw doar 22/80/443; fail2ban pe ssh; HTTPS cu HSTS, `/api/sync/*` doar prin HTTPS (portul 80 doar redirecționează); versiuni nginx și PHP ascunse; limită de corp 40 MB și time-out-uri; limitare de cereri în nginx; actualizări de securitate automate; worker cu limită de memorie.

Rămâne al tău: păstrarea cheii private SSH (cu parolă, în siguranță); parola de aplicație Gmail și `SYNC_TOKEN` (dacă se scurg, le rotești: revoci parola la Google, rulezi `make-sync-token` și actualizezi ambele `.env`); contul Oracle și Google cu verificare în doi pași; restricționarea portului 22 la IP-ul tău în security list (opțional); ținerea sub control a migrărilor (trebuie să fie compatibile cu lansarea anterioară, pentru că rollback-ul nu le anulează); reînnoirea domeniului propriu, dacă ai unul; verificarea periodică a alertelor de buget.

## L. Testul local al scripturilor (opțional)

`deploy/oracle/test/run-local.sh` pornește un Ubuntu 24.04 cu systemd într-un container podman, rulează `provision.sh` de două ori, apoi `deploy.sh`, verifică site-ul și testează rollback-ul cu o lansare stricată intenționat. Folosește doar porturile locale 2222 și 8081.
