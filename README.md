# CenoSzukacz

Polska porównywarka cen. Wpisujesz nazwę produktu albo kod kreskowy i widzisz oferty sklepów od najtańszej.

**Strona: [cenoszukacz.maszmnie.pl](https://cenoszukacz.maszmnie.pl/)** (wersja 1.0 beta)

[![CenoSzukacz, porównywarka cen](assets/img/og-image.png)](https://cenoszukacz.maszmnie.pl/)

## Co potrafi

- Szuka po nazwie produktu lub po kodzie kreskowym.
- Układa oferty od najtańszej i pozwala wybrać jeden sklep z listy.
- Każda oferta ma cenę i prowadzi prosto do sklepu, bez linków partnerskich.
- Przy szukaniu po nazwie może dołączyć oferty z Allegro, OLX i Ceneo oraz z AliExpress i Temu.
- Działa bez zakładania konta. Każdy ma 3 nowe wyszukania dziennie.
- Bezpłatny kod VIP daje 10 nowych wyszukań dziennie, 3 alerty cenowe z historią cen do 90 dni i historię wyszukiwań z 30 dni.

## Uruchomienie na Windows

Potrzebujesz PHP 8.3 w `PATH` z rozszerzeniami `curl`, `json`, `openssl` i `pdo_sqlite` oraz własnego klucza [SerpAPI](https://serpapi.com/).

W PowerShellu, w katalogu projektu:

```powershell
$env:SERPAPI_KEY = "twój_klucz"
.\start-php.bat
```

Strona otworzy się pod adresem http://127.0.0.1:8000/.

Z samym kluczem SerpAPI działa podstawowe wyszukiwanie. Dodatkowe sklepy, limity, kody VIP i alerty wymagają osobnej konfiguracji. Każde nowe wyszukanie zużywa zapytania z Twojego konta SerpAPI.

## Technologia

PHP 8.3, SQLite i jeden plik `index.html` (HTML, CSS, JavaScript). Bez frameworków i budowania.

## Prawa

Kod jest własnościowy. Wszelkie prawa zastrzeżone.

---

# CenoSzukacz (English)

A Polish price comparison site. Enter a product name or a barcode and see shop offers, cheapest first.

**Website: [cenoszukacz.maszmnie.pl](https://cenoszukacz.maszmnie.pl/)** (version 1.0 beta, in Polish)

## Features

- Searches by product name or barcode.
- Sorts offers from the cheapest and lets you pick a single shop from a list.
- Every offer has a price and links straight to the shop, with no affiliate links.
- Name searches can also include offers from Allegro, OLX and Ceneo, and from AliExpress and Temu.
- No account needed. Everyone gets 3 new searches a day.
- A free VIP code gives 10 new searches a day, 3 price alerts with up to 90 days of price history, and a 30-day search history.

## Running on Windows

You need PHP 8.3 in your `PATH` with the `curl`, `json`, `openssl` and `pdo_sqlite` extensions, and your own [SerpAPI](https://serpapi.com/) key.

In PowerShell, in the project folder:

```powershell
$env:SERPAPI_KEY = "your_key"
.\start-php.bat
```

The site opens at http://127.0.0.1:8000/.

The SerpAPI key alone is enough for basic search. Extra shops, limits, VIP codes and alerts need separate configuration. Every new search uses queries from your SerpAPI account.

## Technology

PHP 8.3, SQLite and a single `index.html` file (HTML, CSS, JavaScript). No frameworks, no build step.

## Rights

This code is proprietary. All rights reserved.
