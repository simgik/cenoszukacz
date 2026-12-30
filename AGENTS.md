# CenoSzukacz: zasady pracy z kodem

[CenoSzukacz](https://cenoszukacz.maszmnie.pl/) porównuje ceny w polskich sklepach po nazwie albo kodzie kreskowym. PHP 8.3, SQLite i jeden plik `index.html` (HTML, CSS, Vanilla JS). Bez frameworków, zależności i budowania. Kod jest własnościowy.

## Pliki

- `index.html`: strona główna i cały interfejs wyszukiwania.
- `search.php`: wyszukiwanie. Przyjmuje `POST`, zwraca JSON. `only=intl` (Temu, AliExpress) i `only=pl` (Allegro, OLX, Ceneo) to dodatkowe źródła, o które strona pyta równolegle.
- `premium.php`: kod VIP, alerty cenowe i historia. `admin.php`: panel autora. `przerwa.php`: strona limitu, przerwy i błędów. `regulamin.html`: regulamin.
- `assets/site.php`: ustawienia, kody VIP i ciasteczko Premium.
- `assets/search/guard.php`: cache wyników, limity dzienne i wspólny budżet zapytań do dostawcy.
- `assets/alerts/store.php`: baza alertów. `assets/alerts/mail.php`: wysyłka e-maili.
- `assets/tools/`: worker alertów `price-alerts-worker.php` (`check`, `backup`, `usage`, `smtp-test`), router lokalnego serwera i wzory konfiguracji.

## Zasady

- KISS. W interfejsie pokazuj, co użytkownik zyska i co ma zrobić dalej, z najmniejszą liczbą kroków i elementów. W kodzie korzystaj z istniejących mechanizmów; nową warstwę lub zależność dodawaj tylko, gdy wymaga jej zadanie.
- Układ mobile-first, akcent `#f98100`, lokalne fonty Barlow, jasny przycisk wyszukiwania, trzy miejsca na reklamy pod wynikami. Po zmianie wyglądu sprawdź szerokość ≤375 px.
- Oferta musi mieć cenę i bezpośredni adres sklepu. Bez linków partnerskich i prowizji.
- Frazy nie trafiają do adresu URL ani do dziennika błędów. Szczegóły odpowiedzi dostawcy nie trafiają do użytkownika.
- Nowe źródło ofert i zewnętrzne śledzenie wymagają zgody właściciela.
- Klucze, hasła, kody VIP i bazy leżą poza repozytorium. W repo są tylko wzory `*.example*`.

## Jak to działa

- Główny dostawca to SerpAPI: Google Shopping PL dla nazw, Google PL dla kodów kreskowych.
- Kod kreskowy ma osobną walidację, jedno zapytanie do dostawcy, gdy wyniku nie ma w cache, i wspólny cache dla wersji ze spacjami i bez. Zwracamy oferty z dokładnym kodem i ceną w PLN. Wielopak wymaga jawnego dopasowania kodu opakowania. Kody do testów: `5099206107885` (Logitech MX Master 3S for Business), `5449000000996` (Coca-Cola 330 ml).
- Cache ma 60 minut i jest wspólny dla wszystkich. Klucz to HMAC znormalizowanej frazy i konfiguracji dostawców.
- Limit nowych wyszukań na adres IP (IPv6: sieć /64): 3 dziennie bez kodu, 10 z kodem (`Guard::DAILY`, `DAILY_PREMIUM`), do północy w Polsce. Główne wyszukanie, `only=intl` i `only=pl` mają osobne liczniki. Wynik z cache się nie liczy; po awarii dostawcy wyszukanie wraca do puli. Kod VIP i hasło panelu: 10 prób na 15 minut z jednego adresu. Adres klienta to ostatni wpis `X-Forwarded-For`, gdy żądanie przychodzi z adresu prywatnego (serwer proxy).
- Premium działa na wspólne kody, bez kont, logowania i płatności. Kod wpisuje się raz na `/premium`; pamięta go ciasteczko `__Host-ceno_vip` (losowy identyfikator przeglądarki i kod). Serwer nie zapisuje, kto ma jaki kod. Wielkość liter, spacje i polskie znaki nie mają znaczenia. Usunięty kod przestaje działać przy następnym wejściu.
- Premium daje 10 nowych wyszukań dziennie, 3 aktywne alerty z historią cen do 90 dni, historię wyszukiwań z 30 dni (maks. 100 fraz, tylko `localStorage`) i osobne teksty w miejscach na reklamy.
- Pod polem wyszukiwania jest kupon VIP z linkiem do `/premium` i małe „Nie masz kodu? Skontaktuj się z nami” (mail). Z ważnym kodem kupon prowadzi do alertów i historii, a przy ofertach jest „Ustaw alert”.
- Alerty: wiersz `accounts` to skrót identyfikatora przeglądarki, powstaje przy pierwszym alercie. Wejście z ważnym kodem przedłuża sprawdzanie o 30 dni, wejście z usuniętym kodem je zatrzymuje. Po 90 dniach bez ważnego kodu worker usuwa wpis z alertami. Worker działa z crona co 20 minut i sprawdza maks. 5 różnych fraz dziennie; podczas przerwy nie pyta. Alarm kończy się po osiągnięciu ceny docelowej.
- `przerwa.php`: `index.html` wybiera wariant po polu `reason` lub `down` z `search.php`, nigdy po samym kodzie 429, bo wysyła go też serwer proxy. `dzis` = limit dzienny osoby. `miesiac` = do końca budżetu dostawcy zostało 10 zapytań (`Guard::PAUSE_MARGIN`, limit `monthly_upstream` w konfiguracji) albo dostawca zwrócił 429. Oba to drukujący się paragon. `przerwa` = włączona ręcznie. `awaria` = 503 (zły klucz, błąd serwera lub bazy). Powód jest szarym drukiem w prawym dolnym rogu. Ta sama strona pokazuje błędy 403 i 404; `/search.php` (POST), `/premium` i `/admin` są z tego wyłączone.
- Pole wyszukiwania ma przycisk X. Przy wynikach z co najmniej 2 sklepów lista „Wszystkie sklepy” filtruje oferty bez nowych zapytań; znaczek „Najtańszy” zostaje tylko przy najtańszej ofercie ogółem. Filtra kategorii nie ma, bo dostawca nie zwraca kategorii.

## Uruchomienie i sprawdzanie

- Windows: `start-php.bat` otwiera http://127.0.0.1:8000/. Potrzebne PHP 8.3 z `curl`, `json`, `openssl` i `pdo_sqlite` oraz klucz SerpAPI w zmiennej `SERPAPI_KEY`.
- Wzory konfiguracji: `assets/tools/search-config.example.php` i `assets/tools/alerts-config.example.php`. Ścieżki do swoich plików podaj w `CENOSZUKACZ_SEARCH_CONFIG` i `CENOSZUKACZ_ALERTS_CONFIG`.
- Po zmianie PHP: `php -l plik.php`, potem sprawdź tylko to, co się zmieniło.
- Prawdziwe wyszukanie zużywa płatne zapytania. Rób je tylko przy zmianie dostawcy; limity sprawdzaj na osobnej bazie albo pustym żądaniem.
