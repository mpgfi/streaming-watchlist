# Mejlpåminnelser (PHP)

Låter varje besökare bevaka titlar med sin egen e-postadress. Inget skickas förrän adressen är bekräftad (dubbel opt-in), varje mejl har en avregistreringslänk, och adresser syns aldrig för andra besökare.

## Installera (en gång)
1. Ladda upp mappen `remind/` till din webbserver, bredvid `index.html` (t.ex. `https://din-doman.se/bevakning/remind/`).
2. Kopiera `config.sample.php` till `config.php` och fyll i: sidans adress, adressen till `api.php`, en lång slumpad `secret`, avsändaradress och SMTP-uppgifter från ditt webbhotell. Lägg helst `data_dir` utanför webbroten.
3. I `index.html`, sätt raden `const REMIND_API = "";` till `const REMIND_API = "remind/api.php";`. (Tom = funktionen är dold.)
4. Schemalägg `notify.php` hos webbhotellet (cPanel/Crontab, "Cron Jobs"), t.ex. varje dag kl. 11:15 svensk tid:
   `php /sökväg/till/remind/notify.php`
   Eller, om du bara kan anropa en webbadress: `https://din-doman.se/bevakning/remind/notify.php?key=DIN_SECRET`
   Första körningen sparar bara utgångsläget och skickar inget.

## Vad som skickas
- Titel som du bevakar får nytt datum, ny status, ny titel/säsong, eller tjänsten ändras.
- En titel läggs till på listan och matchar en bevakad titel (t.ex. nyckelordet "Landman").
- Premiärdagen (kl. ca 11 den dagen).
Allt samlas i ett mejl per person och körning. Skickas något inte (SMTP-fel) provar nästa körning igen utan dubbletter.

## Skydd mot spam och missbruk
Dubbel opt-in, högst ett mejl per adress var 30:e minut, högst 8 försök per IP och timme, dolt honeypot-fält mot bottar, max 30 bevakningar per person, obekräftade adresser raderas efter 3 dygn, avregistrering raderar allt. Datamappen skyddas av `.htaccess` (och bör ligga utanför webbroten).

## Test
`php -l api.php notify.php lib.php` kontrollerar syntaxen. Prova sedan själv: bevaka en titel med din egen adress, klicka bekräftelselänken, kör `php notify.php`, ändra något i `watchlist.json` på en testkopia och kör igen.
