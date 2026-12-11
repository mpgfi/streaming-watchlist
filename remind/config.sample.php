<?php
// Kopiera till config.php och fyll i. config.php ska ALDRIG läggas på GitHub.
return [
    // Adressen till själva sidan (index.html), med avslutande snedstreck eller filnamn.
    'site_url'      => 'https://din-doman.se/bevakning/',
    // Adressen till api.php (används i länkarna i mejlen).
    'api_url'       => 'https://din-doman.se/bevakning/remind/api.php',
    // Hemlig sträng, minst 32 slumptecken. Används för avregistreringslänkar och för notify.php?key=...
    'secret'        => 'BYT-MIG-till-minst-32-slumpmässiga-tecken',
    // Avsändare och SMTP (uppgifterna finns hos webbhotellet).
    'mail_from'     => 'bevakning@din-doman.se',
    'mail_from_name'=> 'Bevakningslista',
    'smtp_host'     => 'mail.din-doman.se',
    'smtp_port'     => 465,
    'smtp_secure'   => 'ssl',   // 'ssl' (port 465), 'tls' (STARTTLS, port 587) eller 'none' (bara för test)
    'smtp_user'     => 'bevakning@din-doman.se',
    'smtp_pass'     => 'lösenord',
    'smtp_verify_peer' => true,
    // Var adresser sparas. Helst en mapp UTANFÖR webbroten, t.ex. '/home/dittkonto/bevakning-data'.
    'data_dir'      => __DIR__ . '/data',
    'watchlist_url' => 'https://raw.githubusercontent.com/mpgfi/streaming-watchlist/main/watchlist.json',
    // Gränser mot missbruk
    'max_watch'     => 30,
    'ip_per_hour'   => 8,
];
