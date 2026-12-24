# Minos — moderacja postów dla phpBB

Rozszerzenie phpBB 3.3, które przed publikacją wysyła nowe posty do bramy Wergiliusz
(usługa Minos) i stosuje werdykt, który brama odsyła podpisanym webhookiem: publikuje post,
publikuje go z zamaskowanymi fragmentami albo zostawia w kolejce do zatwierdzenia.

> **Stan:** trasa B2B bramy jest otwarta produkcyjnie od 25 października 2026 r. Klucz i
> sekret webhooka wydaje operator bramy. Bez klucza rozszerzenie można wypróbować z atrapą
> bramy (opis dla programistów:
> <https://github.com/minos-moderation/plugin-phpbb/blob/main/docs/development.md>).

## Wymagania

- phpBB 3.3, PHP 7.4 lub nowszy z rozszerzeniem cURL;
- forum dostępne pod publicznym adresem `https://` w domenie (nie adres IP): tam brama
  odsyła werdykty;
- klucz B2B (`wgb2b_…`) i sekret webhooka od operatora bramy. Operator wydaje je do adresu
  webhooka, który pokazuje zainstalowane rozszerzenie, więc nie musisz ich mieć przed instalacją;
- działający cron phpBB, najlepiej uruchamiany z systemu co 5 minut (patrz „Zadanie cron”).

## Instalacja

1. Pobierz paczkę ZIP z wydania: <https://github.com/minos-moderation/plugin-phpbb/releases>
   (albo zbuduj ją poleceniem `bash bin/build-zip.sh`; plik pojawi się w `build/`). Kopia
   repozytorium bez katalogu `vendor/` nie zadziała.
2. Rozpakuj ją do katalogu `ext/` forum, tak aby powstał katalog `ext/minos/moderation/`.
3. W panelu administracji: **Dostosowywanie → Zarządzanie rozszerzeniami → „Minos — moderacja
   postów” → Włącz** (nazwy w panelu zależą od pakietu językowego; po angielsku *Customise →
   Manage extensions*).
4. Otwórz **Rozszerzenia → Minos → Ustawienia moderacji** i skopiuj **adres webhooka** (patrz
   niżej). Klucza jeszcze nie potrzebujesz: ocenianie jest wyłączone, a strona pokazuje adres od
   razu.
5. Przekaż ten adres operatorowi bramy. Operator rejestruje go razem z kluczem i odsyła klucz
   (`wgb2b_…`) oraz sekret webhooka; sekret podaje tylko raz.
6. Na tej samej stronie wpisz klucz i sekret, wybierz profil oceny i tryb awarii, ustaw „Oceniaj
   nowe posty” na „Tak” i zapisz.

Jeśli klucz wydano wcześniej, bez adresu webhooka albo z innym adresem, przekaż operatorowi adres z
kroku 4, zanim włączysz ocenianie: bez niego brama odrzuca posty (`brak_webhooka`) albo odsyła
werdykty gdzie indziej.

**Sprawdzaj działanie kontem, które ma już co najmniej 3 posty.** Postów nowych kont (domyślnie
mniej niż 3 posty) rozszerzenie zwykle nie ocenia: phpBB sam kieruje je do kolejki do
zatwierdzenia. Nie ocenia też postów administratorów i moderatorów forum. Test takim kontem
wygląda, jakby rozszerzenie nie działało (patrz „Których postów rozszerzenie nie wstrzymuje”).

Po instalacji ocenianie jest wyłączone: rozszerzenie niczego nie wstrzymuje, dopóki go nie
włączysz. Włączone bez poprawnego adresu bramy, klucza lub sekretu wstrzymuje nowe posty i od
razu stosuje do nich tryb awarii, a każda strona panelu administracji mówi, czego brakuje.

Paczka zawiera tylko to, co ładuje phpBB, oraz źródła dołączonej biblioteki
`minos-moderation/client-php` (`vendor/minos-moderation/client-php/src/`). Nie zawiera
testów, atrapy bramy, `composer.lock` ani plików `composer.json` bibliotek; własny
`composer.json` rozszerzenia zostaje, bo bez niego phpBB nie zainstaluje rozszerzenia.

## Aktualizacja

Nową wersję instaluj zawsze w tej kolejności:

1. **Dostosowywanie → Zarządzanie rozszerzeniami → „Minos — moderacja postów” → Wyłącz** (nie „Usuń
   dane”: to usunęłoby zapisane werdykty, ustawienia, klucz i sekret).
2. Zastąp katalog `ext/minos/moderation/` zawartością nowej paczki (usuń stary katalog i
   rozpakuj nową paczkę na jego miejsce).
3. **Włącz** rozszerzenie: phpBB uruchamia wtedy migracje nowej wersji (nowe ustawienia i
   kolumny tabeli rozszerzenia). Ustawienia, klucz i sekret zostają. Aktualizacja nigdy nie włącza
   zgody na przekazywanie tekstu; włącza ją wyłącznie administrator.

Jeśli forum przekazywało teksty do recenzji, krok 1 cofa zgodę w bramie (patrz „Zgłaszanie
błędnych werdyktów”); gdy brama tego nie potwierdzi, wycofanie czeka i jest wysyłane po kroku 3.
Aktualizacja z wersji 0.2.0 odtwarza z jej zgłoszeń i czekających wycofań zapis, pod którymi
kluczami wysłano teksty.

Nie podmieniaj plików włączonego rozszerzenia: phpBB nie uruchomi wtedy migracji, a kod nowej
wersji odwoła się do kolumn, których nie ma w bazie (np. przy doręczeniu werdyktu na webhook),
i zakończy się błędem bazy danych. W czasie aktualizacji, gdy rozszerzenie jest wyłączone,
webhook odpowiada `404` (brama ponawia doręczenie), a wstrzymane posty czekają w kolejce; co
dzieje się z nimi po ponownym włączeniu — patrz „Wyłączenie”.

## Ustawienia

| Ustawienie | Domyślnie | Znaczenie |
|---|---|---|
| Oceniaj nowe posty | wyłączone | Wyłączone rozszerzenie nic nie robi — patrz „Wyłączenie”. |
| Adres bramy | `https://gateway.wergiliusz.app` | Tylko `https://`. `http://` jest dozwolone wyłącznie dla `localhost` / `127.0.0.1` (testy z atrapą bramy). |
| Klucz API | — | Klucz `wgb2b_…`. Strona pokazuje tylko jego początek; puste pole zachowuje zapisany klucz. |
| Sekret webhooka | — | Sekret podany raz, razem z kluczem. Strona pokazuje tylko jego początek; puste pole zachowuje zapisany sekret. Bez sekretu każde doręczenie jest odrzucane. |
| Profil oceny | `forum_adult` | `forum_adult` („Forum dla dorosłych”) albo `forum_teen` („Forum dla dzieci i młodzieży”, ocena surowsza). Profil musi być dozwolony dla klucza. |
| Tryb awarii | **fail-closed** | Co zrobić z postem bez werdyktu — patrz „Tryb awarii”. |
| Czas oczekiwania na werdykt | 20 minut | Od 20 do 1440 minut, liczone od chwili, gdy brama przyjęła post (odpowiedź `202`); dla postu, którego brama jeszcze nie przyjęła (np. była przeciążona) — od jego wstrzymania. Brama próbuje doręczyć werdykt do chwili krótko przed upływem 15 minut od przyjęcia postu (przy domyślnych ustawieniach bramy około 12 minut); po tym czasie (z zapasem) post obsługuje tryb awarii. |
| Werdykt „ocenzurowane” | publikuj z maskowaniem | Publikacja tekstu z zamaskowanymi fragmentami albo pozostawienie w kolejce. |
| Werdykt „zablokowane” | zostaw w kolejce | Pozostawienie w kolejce albo miękkie usunięcie (moderator może post przywrócić). Post z sygnałem `wsparcie` nigdy nie jest usuwany ani cofany automatycznie: nowy zostaje w kolejce, opublikowany zostaje opublikowany i trafia do zgłoszeń moderatorów (patrz „Wsparcie”). |
| Przekazuj tekst do recenzji | **wyłączone** | Zgoda na wysyłanie tekstu postu razem ze zgłoszeniem błędnego werdyktu — patrz „Zgłaszanie błędnych werdyktów”. Włącza ją wyłącznie człowiek: instalacja ani aktualizacja nigdy jej nie włączają. Wyłączenie cofa zgodę (wycofanie w bramie). |
| Fora | wszystkie | Fora, w których nowe posty są oceniane. |
| Grupy użytkowników | wszystkie | Oceniane są posty członków zaznaczonych grup (wystarczy jedna z nich); posty pozostałych użytkowników publikują się jak dawniej i nic o nich nie trafia do bramy. Liczy się tylko przyjęte członkostwo (nie prośba o dołączenie); gość należy do grupy gości. Jeśli żadna z zaznaczonych grup już nie istnieje, oceniane są posty wszystkich. Wybieraj grupy, z których użytkownik nie wystąpi sam (specjalne grupy phpBB, zamknięte, ukryte): z grupy otwartej członek może wystąpić w swoim panelu i od tej chwili pisać bez oceny — lista w ustawieniach oznacza takie grupy. |

Klucz i sekret są przechowywane w tabeli `config_text` phpBB, która nie trafia do pamięci
podręcznej ładowanej przy każdej stronie. Nie pojawiają się w żadnym dzienniku ani
komunikacie błędu.

## Adres webhooka

Strona ustawień pokazuje adres, który trzeba przekazać operatorowi bramy przy rejestracji
klucza, na przykład:

- `https://forum.example.pl/app.php/minos/webhook`, albo
- `https://forum.example.pl/minos/webhook`, jeśli forum ma włączone przyjazne adresy URL.

Brama wysyła werdykty tylko na adres `https://` z nazwą domeny (nigdy na adres IP), tylko do
hostów zapisanych przy kluczu i nie podąża za przekierowaniami.

Gdy webhook odrzuca doręczenia z nieprawidłowym podpisem, strona ustawień mówi, ile ich było
od ostatniego przyjętego doręczenia, kiedy przyszło ostatnie i dlaczego zostało odrzucone:
podpis nie pasuje do zapisanego sekretu (sprawdź sekret), czas podpisu różni się od zegara
serwera forum o ponad 5 minut (sprawdź zegar serwera) albo doręczenie nie miało poprawnego
nagłówka podpisu (np. usuwa go serwer pośredniczący). Dzięki temu zły sekret albo
rozregulowany zegar widać bez przeglądania dzienników. Brama zawsze dostaje tę samą odpowiedź
`401`, bez powodu; sekretu, nagłówka ani treści doręczenia rozszerzenie nigdzie nie zapisuje.
Komunikat znika po pierwszym doręczeniu z poprawnym podpisem albo po zapisaniu nowego
sekretu. Doręczenie z nieprawidłowym podpisem może wysłać każdy, kto zna adres webhooka, więc
pojedynczy komunikat nie musi oznaczać błędu ustawień.

## Jak to działa

1. Użytkownik wysyła nowy temat lub odpowiedź. Rozszerzenie kieruje post do kolejki do
   zatwierdzenia (autor widzi zwykły komunikat phpBB o poście czekającym na akceptację) i
   od razu wysyła go do bramy — chyba że trwa przerwa w wysyłaniu po odmowie bramy (patrz
   „Tryb awarii”): wtedy post wyśle zadanie cron. Autor czeka na odpowiedź bramy najwyżej
   10 sekund; jeśli jej nie ma, post czeka w kolejce na ponowienie.
2. Brama przyjmuje post (`202`) i ocenia go w tle — dla kluczy darmowych nawet do 15 minut.
3. Werdykt przychodzi na adres webhooka, podpisany sekretem. Rozszerzenie sprawdza podpis
   (niepodpisane, sfałszowane i przeterminowane doręczenia są odrzucane), odpowiada od razu
   i dopiero potem, w tym samym żądaniu webhooka, stosuje werdykt (na serwerze z PHP-FPM
   brama ma wtedy już odpowiedź). Publikacja wysyła przy tym zwykłe powiadomienia phpBB;
   e-maile z nimi phpBB domyślnie odkłada do swojej kolejki e-maili, a gdy kolejka jest
   wyłączona (rozmiar paczki e-maili 0), wysyła je w tym żądaniu:

   | Werdykt | Post do 3000 znaków | Post dłuższy (oceniony tylko początek) |
   |---|---|---|
   | `bezpieczne` | publikacja; z `wsparcie` publikacja i zgłoszenie w panelu moderatora („Zgłoszone posty”) | tryb awarii, jak przy `nieocenione` |
   | `ocenzurowane` | publikacja tekstu z zamaskowanymi fragmentami (bez formatowania; oryginał zostaje w tabeli rozszerzenia przez 30 dni, potem jest usuwany) albo kolejka — wg ustawienia; bez zamaskowanego tekstu zawsze kolejka; post opublikowany z `wsparcie` dostaje też zgłoszenie w panelu moderatora | zawsze kolejka |
   | `zablokowane` | kolejka albo miękkie usunięcie — wg ustawienia; z `wsparcie` zawsze kolejka | tak samo |
   | `nieocenione` | tryb awarii | tryb awarii |

   Zamaskowany tekst zastępuje treść postu tylko wtedy, gdy ma dokładnie tyle znaków co
   tekst wysłany do bramy i różni się od niego wyłącznie znakami `█`, tytuł i ankieta
   wysłane razem z postem zostały nietknięte (rozszerzenie nigdy nie zmienia tytułu ani
   ankiety), a wysłany tekst jest
   dokładnie tym, co napisał autor (post bez formatowania BBCode, cytatów i atrybutów —
   inaczej publikacja zmieniłaby więcej niż zamaskowane słowa). W każdym innym wypadku post
   zostaje w kolejce z notatką „zamaskowany tekst wymaga ręcznego zastosowania”, a
   zamaskowany tekst widać w panelu moderatora i na liście w ustawieniach rozszerzenia.
   Zamaskowany tekst jest publikowany dopiero po sprawdzeniu, że rzeczywiście zapisał się w
   bazie. Jeśli zapis się nie uda, post zostaje w kolejce — oryginalny tekst nigdy nie
   zostaje opublikowany zamiast zamaskowanego.
4. Każda decyzja rozszerzenia trafia do dziennika moderatorów (autor wpisu: Anonymous, opis:
   „Minos …”, z tematem postu; treści postu tam nie ma). Te wpisy należą do forum: nie
   znikają po 30 dniach razem z danymi rozszerzenia (patrz „Zadanie cron”), tylko zostają w
   dzienniku jak każdy inny jego wpis, według zasad forum. Powiadomienia o nowym poście (dla obserwujących temat i forum, zakładki,
   cytowanych) wychodzą raz, w chwili publikacji przez rozszerzenie; jeśli post zatwierdził
   moderator, powiadamia wyłącznie phpBB.

   Powiadomienie phpBB „post/temat czeka na zatwierdzenie” o poście, który rozszerzenie
   wstrzymało do oceny, pojawia się od razu tylko na liście powiadomień na forum: e-mail z
   nim (i inne wiadomości) rozszerzenie wstrzymuje. Gdy rozszerzenie opublikuje post,
   powiadomienie znika z listy, a e-mail nie wychodzi wcale. Gdy zostawi post w kolejce dla
   moderatora (werdykt, tryb awarii fail-closed, brak tekstu do oceny, post zmieniony w
   czasie oceny), moderatorzy dostają to powiadomienie jeszcze raz, tym razem także e-mailem
   (jeśli mają je włączone; phpBB domyślnie powiadamia o postach czekających na zatwierdzenie
   tylko na forum, e-mail moderator włącza w ustawieniach powiadomień w panelu użytkownika) — jeden raz na post: gdy post wróci do kolejki ponownie (np.
   spóźniony werdykt, poprawka), powiadomienie zostaje na liście, a drugi e-mail nie wychodzi. O postach, których rozszerzenie nie wstrzymuje,
   phpBB powiadamia jak zwykle. Jeśli wyłączysz ocenianie w ustawieniach, gdy posty czekają
   na werdykt, moderatorzy dostają wtedy e-mail o każdym z nich (od tej chwili decydują o
   nich sami). Po wyłączeniu rozszerzenia w menedżerze rozszerzeń e-mail o nich nie wyjdzie:
   posty widać w kolejce i na liście powiadomień.

Ten sam werdykt doręczony dwa razy jest stosowany raz. Jeśli moderator zatwierdził lub
usunął post, zanim przyszedł werdykt, decyzja moderatora zostaje, a werdykt jest pomijany.
Jeśli autor albo moderator poprawi post, który czeka na werdykt (także sam tytuł tematu albo
ankietę), post zostaje w kolejce i jest oceniany od nowa jako `phpbb:<numer>.<wersja>`;
werdykt dla poprzedniej wersji nie zostanie zastosowany.

## Tryb awarii

Minos nigdy nie zgaduje werdyktu. Gdy go nie ma — brama odpowiedziała `nieocenione`,
werdykt nie nadszedł w wyznaczonym czasie, brama odrzuciła żądanie z powodu konfiguracji,
oceniła tylko początek długiego postu, post nie ma tekstu do oceny (np. sam obrazek,
załącznik, link bez widocznego opisu albo sam tytuł) albo ocenianie jest włączone, ale brakuje klucza, sekretu lub poprawnego adresu bramy — decyduje
tryb awarii:

- **fail-closed** (domyślnie): post zostaje w kolejce do zatwierdzenia i czeka na
  moderatora; w panelu moderatora widać, dlaczego.
- **fail-open**: post zostaje opublikowany. Taka publikacja jest oznaczona (w dzienniku
  moderatorów i na liście w ustawieniach jako „opublikowany bez oceny”). Jeśli werdykt
  przyjdzie później, rozszerzenie go zastosuje: `zablokowane` cofa post do kolejki (albo
  usuwa go miękko, zgodnie z ustawieniem), `ocenzurowane` maskuje go albo cofa do kolejki,
  `bezpieczne` potwierdza publikację. Post z `wsparcie` nigdy nie jest cofany ani usuwany:
  zostaje opublikowany, a moderatorzy dostają zgłoszenie (patrz „Wsparcie”). Jeśli jednak moderator w międzyczasie coś z postem
  zrobił (usunął, przywrócił, zatwierdził), zostaje decyzja człowieka; sygnał `wsparcie` z
  takiego werdyktu i tak trafia do moderatorów (patrz „Wsparcie”).

Post zostawiony w kolejce przez tryb fail-closed również przyjmie spóźniony werdykt, o ile
moderator nie zdążył go rozpatrzyć.

Poprawka postu, na który werdykt nie nadszedł w czasie oczekiwania — opublikowanego przez
tryb fail-open albo zostawionego w kolejce przez fail-closed — cofa go do kolejki do
zatwierdzenia (także poprawka moderatora), a rozszerzenie ocenia go od nowa jako
`phpbb:<numer>.<wersja>`; spóźniony werdykt dla poprzedniej wersji nie jest już stosowany.
Poprawka postu opublikowanego bez oceny po odpowiedzi `nieocenione` albo po odmowie bramy
nie jest oceniana (patrz „Ograniczenia”).

Gdy brama odmawia z powodu limitów (`429`: limit klucza na minutę, na dobę lub zapytań w
toku, wspólny limit wszystkich kluczy, pełna kolejka) albo jest chwilowo niedostępna (`503`,
`408`, brak połączenia), a także gdy pod adresem bramy odpowiada coś innego niż brama
(odpowiedź `2xx` inna niż `202`, np. strona logowania serwera pośredniczącego — wtedy
komunikat radzi sprawdzić adres bramy), rozszerzenie przestaje wysyłać posty do czasu
wskazanego przez bramę (bez takiego wskazania — na minutę). W tym czasie nowe posty czekają w kolejce i wyśle je zadanie
cron, a zadanie cron po pierwszej takiej odpowiedzi nie wysyła kolejnych paczek. Każda
odmowa z powodu limitów klucza zużywa jego pulę zapytań, więc zamiast odmowy dla każdego
postu jest jedna. Post, którego dotyczyła odmowa, jest ponawiany po czasie wskazanym przez
bramę (albo po 1, 2, 4… minutach). Jeśli przerwa kończy się później niż czas oczekiwania na
werdykt (np. po wyczerpaniu dziennego limitu klucza — do końca doby), post od razu obsługuje
tryb awarii, bez wysyłania. Przerwę widać na stronie ustawień jako komunikat z powodem i
godziną, do której rozszerzenie nie wysyła postów; znika po pierwszym przyjętym poście.
Zapisanie ustawień kończy przerwę: po zmianie klucza (np. na płatny) albo adresu bramy
zapisz ustawienia, aby spróbować od razu — następny post zostanie wysłany (jeśli brama nadal
odmawia, przerwa wraca po tej jednej odmowie).
Odpowiedź `503` z kodem `klucz_odtwarzany`, `magazyn_kluczy_nieuzgodniony` albo
`magazyn_niedostepny` (magazyn kluczy bramy jest chwilowo niedostępny) to też tylko przerwa:
klucz zostaje zapisany i nie jest uznawany za nieważny (nieważny jest dopiero po odpowiedzi
`401`), posty czekają, a rozszerzenie wysyła je ponownie tym samym kluczem po czasie
wskazanym przez bramę (`ponow_za_s`). Strona ustawień pokazuje wtedy kod i godzinę, do której
rozszerzenie czeka.
Gdy brama odrzuca żądanie z innego powodu (np. nieznany klucz, brak webhooka, niedozwolony
profil), ponawianie nie pomoże: posty obsługuje tryb awarii, a kod błędu trafia do
dziennika błędów phpBB i na stronę ustawień, z krótkim objaśnieniem. Strona nie mówi wtedy, że
rozszerzenie działa. Komunikat znika sam, gdy brama przyjmie następny post, albo gdy zmienisz
klucz, adres bramy lub profil; jeśli przyczyna wróci, wraca z następną odmową.

Dokładnie: post przyjmuje wyłącznie odpowiedź `202`, i to tylko wtedy, gdy wymienia go w
polu `przyjete` (post, którego tam brak, jest ponawiany). Ponawiane są też odpowiedź `429` (z
każdym kodem), `408` (liczona jak brak odpowiedzi), każda odpowiedź `5xx`, brak odpowiedzi
(błąd połączenia albo przekroczone 10 sekund) i każda odpowiedź `2xx` inna niż `202` —
nawet taka, która wymienia post w polu `przyjete` — bo to nie jest przyjęcie przez bramę.
Każda inna odpowiedź — `3xx` (np. przekierowanie) i `4xx` inne niż `408` i `429` — jest
traktowana jak błąd konfiguracji.
Gdy błąd dotyczy jednego postu z paczki (pole `element`), tryb awarii obsługuje tylko ten
post, a pozostałe są wysyłane ponownie bez niego.

## Kopia testowa forum

Nie wpisuj klucza i sekretu produkcyjnego forum w jego kopii testowej (np. na serwerze
deweloperskim). Brama odsyła werdykty na adres webhooka zapisany przy kluczu, czyli na forum
produkcyjne, a kopia ma te same numery postów: werdykt dla postu z kopii może trafić na
czekający post o tym samym numerze i przerwać jego ocenę (post zostaje wtedy w kolejce dla
moderatora), a każde zapytanie kopii zużywa limity klucza produkcyjnego. Poproś operatora o
osobny klucz (i sekret) dla kopii testowej.

## Co jest wysyłane, a co nigdy

Do bramy trafia wyłącznie:

- identyfikator `phpbb:<numer postu>` (po poprawce posta czekającego na werdykt:
  `phpbb:<numer>.<wersja>`) — bez treści;
- tekst postu: **pierwsze 3000 znaków**, razem z cytatami — każdy poprzedzony wierszem
  „Kasia napisał(a):” — bo oceniane jest wszystko, co post publikuje, a słowa ujęte w
  `[quote]` nie mogą ominąć moderacji; bez formatowania BBCode/HTML, ale z tekstem atrybutów
  `title` i `alt` (tam też można ukryć słowa), wysyłanym tylko obok innego tekstu. Adres
  linku widoczny dla czytelnika (wklejony adres, `[url]adres[/url]`) jest tekstem i trafia do
  bramy; adres obrazka (`[img]`), nazwa pliku wstawionego załącznika i adres filmu
  (`[flash]`) nie — czytelnik widzi obrazek, plik albo film, a brama nie ocenia obrazów. Pierwszy post nowego tematu jest poprzedzony
  tytułem tematu i pustym wierszem, a jeśli temat ma ankietę — także jej pytaniem i
  opcjami (każda w osobnym wierszu) i pustym wierszem (tytuł i ankieta mieszczą się w tych
  3000 znakach); odpowiedź — własnym tematem, jeśli autor zmienił domyślny „Re: …”. Sam
  tytuł, bez tekstu postu ani ankiety, nie jest wysyłany: taki post obsługuje od razu tryb
  awarii (patrz niżej);
- wybrany profil;
- liczba linków w poście, do 10 domen, na które prowadzą (np. `example.com`), i to, czy to
  pierwszy post autora (dla gościa ten sygnał nie jest wysyłany). Adres obrazka (`[img]`) ani filmu (`[flash]`) nie
  jest linkiem: nie jest liczony ani wysyłany; obrazek, który sam jest linkiem
  (`[url=…][img]…[/img][/url]`), liczy się jako link do adresu z `[url]`.

**Nigdy** nie są wysyłane dane konta autora: jego adres e-mail, adres IP, identyfikator ani
login. Jedyne imiona i nazwy, które opuszczają forum, to te, które autor sam wpisał w treść
postu — przede wszystkim autorzy cytatów (`[quote="Kasia"]` trafia do bramy jako „Kasia
napisał(a):”) — bo brama ocenia je jako część tekstu, tak jak każde inne słowo postu.

Zgłoszenia błędnych werdyktów i wycofania zgody — patrz „Zgłaszanie błędnych werdyktów” — niosą etykiety i liczby;
tekst postu tylko za zgodą.

Klucz API jest wysyłany tylko w nagłówku `X-Gateway-Key`, tylko przez `https://` i nigdy za
przekierowaniem.

## Których postów rozszerzenie nie wstrzymuje

- postów administratorów i moderatorów danego forum;
- postów, które phpBB i tak kieruje do kolejki do zatwierdzenia (użytkownik nie ma w danym
  forum uprawnienia „może pisać bez zatwierdzania”): rozpatruje je moderator w kolejce phpBB
  **bez werdyktu Minosa**, a ich tekst nie jest nigdzie wysyłany. W domyślnej konfiguracji
  phpBB 3.3 dotyczy to nowo zarejestrowanych użytkowników: konto, które ma mniej postów niż
  limit phpBB dla nowych użytkowników (domyślnie 3), należy do grupy nowo zarejestrowanych
  (`NEWLY_REGISTERED`), a ta w forum utworzonym przy instalacji ma rolę „nowy użytkownik”,
  która nie pozwala pisać bez zatwierdzania (sprawdzone w źródle phpBB 3.3; nazwy w panelu
  zależą od pakietu językowego). To zwykle pierwsze posty nowych kont, w tym spam:
  moderator ocenia je bez pomocy Minosa;
- postów użytkowników spoza grup wybranych w ustawieniu „Grupy użytkowników”;
- postów, dla których inne rozszerzenie ustawiło już widoczność;
- postów w forach spoza listy ustawień;
- wszystkich postów, gdy ocenianie jest wyłączone (gdy jest włączone, ale brakuje klucza,
  sekretu lub poprawnego adresu bramy, nowe posty są wstrzymywane i od razu obsługuje je tryb
  awarii).

Post bez tekstu do oceny jest wstrzymywany jak każdy inny i od razu obsługuje go tryb awarii,
bez wysyłania czegokolwiek do bramy; w panelu moderatora ma notatkę „brak tekstu do oceny”.
Tak jest z postem, którego czytelnik widzi tylko obrazek (`[img]`, także `[img=…]`, nawet z
podpisem), załącznik, film albo link bez widocznego opisu (`[url=…] [/url]`), z samym
formatowaniem wokół spacji (np. `[b] [/b]`), z samymi znakami niewidocznymi dla czytelnika
(np. spacja o zerowej szerokości, miękki dywiz, samotny znak łączący bez litery, pusty znak
Braille'a — także obok obrazka albo w opisie linku) i z
nowym tematem albo odpowiedzią z własnym
tematem, w których poza tytułem nie ma tekstu: sam tytuł nigdy nie jest wysyłany. Sam cytat
jest zwykłym tekstem: post zostaje wysłany i oceniony.

Tak samo, od razu w trybie awarii i bez wysyłania czegokolwiek, kończy się post, którego
zapisanego tekstu (albo ankiety) rozszerzenie nie potrafi odczytać, bo zapis phpBB jest
uszkodzony; notatka w panelu moderatora: „nie udało się odczytać tekstu postu”. Do bramy nie
trafia wtedy ani tytuł, ani odczytana część. Posty w starym formacie zapisu z phpBB 3.0
(jeszcze nieprzekonwertowane) są odczytywane razem ze znacznikami i wysyłane do oceny.

## Czas do werdyktu i liczba werdyktów

Strona ustawień pokazuje dla ostatnich 7 dni medianę (P50) i 95. percentyl (P95) czasu od
przyjęcia postu przez bramę (odpowiedź `202`) do doręczenia werdyktu na webhook, liczbę
werdyktów `bezpieczne`, `ocenzurowane`, `zablokowane` i `nieocenione` oraz liczbę postów, na
które werdykt nie nadszedł w czasie oczekiwania. Liczby powstają z dwóch chwil zapisanych przy
każdym poście w tabeli rozszerzenia (przyjęcie i doręczenie); nie zawierają treści postów ani
klucza i nie wymagają żadnych dodatkowych zapytań do bramy. Po poprawce postu czekającego na
werdykt liczy się tylko ocena nowej wersji.

## Wsparcie

Gdy brama zaznaczy `wsparcie` (treść może świadczyć o samookaleczeniu lub kryzysie autora),
rozszerzenie zapisuje to przy poście niezależnie od werdyktu, w dzienniku moderatorów i na
liście ostatnich postów w ustawieniach, i daje moderatorom znak w ich własnej kolejce. To
sygnał, by okazać wsparcie, a nie podstawa do kary: rozszerzenie nigdy nie usuwa, nie cofa
ani nie ukrywa postu z `wsparcie` — decyzję podejmuje człowiek. Nigdy też nie pisze do autora
postu.

- **Post czekający w kolejce do zatwierdzenia** (np. werdykt `zablokowane`, także przy
  ustawieniu „Usuń miękko”) zostaje w niej, z oznaczeniem przy temacie i opisem nad treścią
  posta w panelu moderatora; moderatorzy dostają e-mail o poście w kolejce.
- **Post opublikowany** (werdykt `bezpieczne`, opublikowany zamaskowany tekst, a także post
  opublikowany wcześniej w trybie fail-open, na który przychodzi spóźniony werdykt — również
  `zablokowane`) zostaje opublikowany, a rozszerzenie zgłasza go moderatorom: zgłoszenie
  z powodem „Inne” i tekstem „Minos: potrzebne wsparcie — werdykt …” pojawia się w panelu
  moderatora w „Zgłoszonych postach”, a phpBB powiadamia o nim moderatorów jak o każdym
  zgłoszeniu. Zgłaszającym jest gość (Anonymous); tekst zgłoszenia nie zawiera treści postu.
  Post, który ma już otwarte zgłoszenie (np. od użytkownika), nie dostaje drugiego: phpBB na
  to nie pozwala, a moderatorzy i tak mają go w kolejce zgłoszeń. Gdy phpBB odrzuci zgłoszenie
  z innego powodu (np. dodatkowe sprawdzenie innego rozszerzenia), post zostaje opublikowany,
  a dziennik błędów w panelu administracyjnym dostaje wpis z numerem postu i kodem odmowy.
- **Post, o którym zdecydował już człowiek** (moderator zatwierdził post, usunął go miękko
  albo zmienił po publikacji w trybie fail-open, zanim nadszedł werdykt; albo post poprawiono
  i werdykt dotyczy treści sprzed poprawki): rozszerzenie nie stosuje takiego werdyktu —
  post zostaje taki, jak go zostawił człowiek — ale sygnał `wsparcie` dociera do moderatorów
  tak samo: wpis w dzienniku moderatorów i zgłoszenie w „Zgłoszonych postach” z dopiskiem,
  że werdykt nadszedł po decyzji moderatora albo po edycji postu. Powtórzone doręczenie tego
  samego werdyktu nie tworzy drugiego zgłoszenia. Postu odrzuconego przez moderatora (phpBB
  go wtedy usuwa) nie da się zgłosić: dziennik błędów dostaje wpis z jego numerem.

## Zgłaszanie błędnych werdyktów

Gdy **moderator** postanowi inaczej niż brama, rozszerzenie zgłasza to bramie jako błędny
werdykt (brama liczy takie zgłoszenia, żeby mierzyć, jak często się myli):

- moderator przywraca albo zatwierdza z kolejki post, który brama zablokowała
  (`zablokowane` → `bezpieczne`);
- moderator ukrywa (usuwa miękko) albo odrzuca w kolejce post, który brama przepuściła
  (`bezpieczne` albo `ocenzurowane` → `zablokowane`). Usunięcie miękkie **całego tematu** wielu postów
  nie jest zgłaszane: to jedna decyzja o temacie, a nie jeden błędny werdykt na każdy post.
  Ukrycie pojedynczego postu jest zgłaszane, także wtedy, gdy phpBB robi to przez ukrycie
  tematu z jednym postem.

Nie jest zgłaszane: nic dla postu bez werdyktu (`nieocenione`, brak werdyktu w czasie
oczekiwania, post niewysłany), żadna decyzja samego rozszerzenia (tryb awarii, spóźniony
werdykt), nic, co zrobił ktoś, kto nie jest moderatorem forum, w tym autor usuwający własny post,
nic, gdy moderator potwierdza werdykt bramy, i nic dla posta dłuższego niż 3000 znaków, gdy
brama oceniła tylko jego początek i go nie zablokowała. Rozszerzenie nie odróżnia powodu
miękkiego usunięcia przez moderatora: każde jest decyzją „ukryć”. Każda decyzja moderatora to
jedno zgłoszenie (decyzja odwrócona i podjęta ponownie — kolejne). Zgłoszenie powstaje tylko,
dopóki rozszerzenie przechowuje werdykt (30 dni od rozstrzygnięcia postu, patrz „Zadanie cron”),
i tylko przy włączonym ocenianiu.

**Co opuszcza forum.** Bez zgody: identyfikator postu (`phpbb:<numer>`), etykieta bramy
(werdykt i pierwsza w kolejności alfabetycznej kategoria), etykieta po decyzji moderatora, profil
oceny i `wersja` werdyktu — same etykiety i liczby, bez treści, bez danych konta autora i
moderatora. **Ze zgodą** („Przekazuj tekst do recenzji”: domyślnie wyłączona) do zgłoszenia
dołącza się także tekst postu dokładnie w takiej postaci, w jakiej oceniła go brama (pierwsze
3000 znaków, razem z tytułem tematu i ankietą); brama przekazuje go do ręcznej recenzji przez
człowieka i niczego z niego nie zachowuje. Zgoda jest sprawdzana w chwili **wysłania**
zgłoszenia, nie jego utworzenia: przed każdym zgłoszeniem rozszerzenie czyta z bazy na nowo
zgłoszenie, zgodę, włącznik i klucz, więc zgoda cofnięta w trakcie przebiegu zadania cron
zatrzymuje teksty, które jeszcze czekają. Tekst, który zmienił się od oceny, nie jest wysyłany.
**Co zostaje u recenzenta:** tekst przekazany do recenzji zostaje tam do końca jej okresu
przechowywania, chyba że zgoda zostanie wycofana, zanim klucz zostanie unieważniony (poniżej).

**Dane w forum.** Zgłoszenia czekające na wysłanie są w tabeli rozszerzenia
`minos_reports` (z tekstem, jeśli jest zgoda), wycofania — w `minos_withdrawals`, a zapis, że pod
kluczem wysłano tekst (odcisk SHA-256 klucza, numer zgłoszenia i chwila, bez treści) — w
`minos_relayed`, do potwierdzenia albo zakończenia wycofania wszystkiego pod tym kluczem. Zgłoszenie jest
usuwane 30 dni po utworzeniu, także niewysłane i z tekstem (także przy wyłączonym
ocenianiu); po przyjęciu zgłoszenia przez bramę jego tekst jest usuwany od razu.

**Odpowiedzi bramy.** `200` kończy sprawę: zgłoszenie zostało policzone. Jeśli recenzja odrzuciła
przekazany tekst (`odrzucone`), strona ustawień mówi, że tekst został utracony (zgłoszenie jest
policzone, tekst nie jest wysyłany ponownie); `wylaczone` i `bez_tresci` nie są błędem. Odpowiedzi
`429`, `502`, `503`, każda inna `5xx`, `408` i brak połączenia zostawiają to samo zgłoszenie w
kolejce: jest wysyłane ponownie po czasie z `ponow_za_s`, a bez niego po minucie, 2, 4… minutach
do godziny. Każda inna odpowiedź `4xx` jest błędem konfiguracji (kod trafia do dziennika błędów i
na stronę ustawień), a zgłoszenie nie jest wysyłane ponownie. Przy wyłączonym ocenianiu zgłoszenia
czekają i nie są wysyłane.

**Cofnięcie zgody.** Przełączenie „Przekazuj tekst do recenzji” na „Nie” wysyła do bramy
wycofanie wszystkich zgłoszeń (`wszystkie: true`) i usuwa teksty czekających zgłoszeń. Wycofanie
jest ponawiane, aż brama je potwierdzi (`200`) — także po restarcie, także przy wyłączonym
ocenianiu i mimo błędu innego wiersza; strona ustawień pokazuje, ile czeka. Błąd `4xx` inny niż `429`
(np. odrzucony klucz) nie ustępuje od ponawiania: trafia na stronę ustawień i do dziennika błędów,
a wycofanie zostaje w kolejce (próba co godzinę), więc trzeba poprawić klucz albo cofnąć zgodę u
recenzenta ręcznie (u operatora bramy). Wycofanie czeka na zgłoszenie z tekstem, które jest
właśnie wysyłane, i idzie zaraz po nim, w tym samym przebiegu. Tekst wysłany bez odpowiedzi bramy
liczy się jako przekazany i też jest wycofywany. Wycofanie wszystkiego idzie przed wycofaniami
pojedynczych postów. Zgodę wyłączoną poza stroną ustawień (w bazie danych, poleceniem
`config:set`, przez przywrócenie kopii) cofa najbliższy przebieg zadania cron: usuwa czekające
teksty i wysyła wycofanie pod każdym kluczem, pod którym wysłano tekst.

Wycofanie, którego brama nie potwierdziła, które czeka na inny klucz albo zakończyło się bez
potwierdzenia, trafia do dziennika błędów i jest widoczne **na każdej stronie panelu
administracji**, z kodem odpowiedzi i z tym, co zostało do zrobienia (nigdy z kluczem ani z tekstem).

**Przed zmianą klucza wycofaj zgodę.** Klucz wycofuje tylko zgłoszenia, które sam wysłał, więc
wycofanie jest wysyłane wyłącznie pod kluczem, dla którego je zakolejkowano (rozszerzenie
przechowuje jego odcisk SHA-256, nigdy sam klucz). Dopóki pod obecnym kluczem wysłano tekst, a
wycofanie wszystkiego pod tym kluczem nie zostało potwierdzone, strona ustawień **odmawia zmiany
klucza**: wyłącz zgodę, poczekaj na potwierdzenie bramy, dopiero potem zmień klucz. Zgłoszenie,
które brama odrzuciła własnym kodem błędu albo policzyła bez przekazania tekstu (`odrzucone`,
`wylaczone`), nie blokuje klucza: tekst nie trafił do recenzji. Gdyby klucz
został zmieniony albo usunięty poza stroną ustawień (w bazie danych, w konsoli, przez przywrócenie
kopii), rozszerzenie samo zakolejkuje wycofanie wszystkiego dla poprzedniego klucza — także przy
włączonej zgodzie, która dotyczy już nowego klucza — i powie o tym w panelu: przywróć poprzedni
klucz, a wycofanie zostanie wysłane. **Jeśli klucz nie wróci przez 30 dni od chwili, w której
rozszerzenie zauważyło zmianę, wycofanie kończy się bez potwierdzenia**: teksty zostają u recenzenta
do końca jego okresu przechowywania, chyba że usunie je operator bramy. Mówi o tym dziennik błędów i
komunikat na każdej stronie panelu, aż zapiszesz ustawienia rozszerzenia. Wycofanie dla
zastąpionego klucza, pod którym nie wysłano żadnego tekstu, niczego nie obejmuje i kończy się razem z
kluczem (wpis w dzienniku błędów podaje samą liczbę).

**Unieważniony klucz możesz zmienić od razu.** Blokadę zdejmuje bez potwierdzenia tylko jedna
odpowiedź: pierwsze `401` z kodem bramy `brak_klucza` (brama nie zna klucza), na post, zgłoszenie
albo wycofanie. Od tej chwili nowy klucz możesz wpisać w każdym momencie, cokolwiek brama odpowie
później i cokolwiek innego poza adresem bramy zapiszesz w ustawieniach; blokada wraca dopiero, gdy
brama przyjmie coś pod starym kluczem, bo wtedy klucz działa i może wycofać swoje teksty. Odmowa
dotyczy adresu bramy, z którego przyszła: gdy zmieniasz też adres, zapisz najpierw sam adres, a
nowy klucz wpiszesz po odmowie spod nowego adresu. Klucz podmieniony w bazie danych i przywrócony
też czeka na nową odmowę. Wycofanie dla starego klucza zostaje w kolejce i idzie do swojego końca
(30 dni od zmiany, patrz „Zadanie cron”), a panel mówi, że teksty przekazane pod tym kluczem
trzeba wycofać u operatora bramy. Blokady nie zdejmuje `403` (`nie_ta_powierzchnia`), `401` spoza
bramy (serwer pośredniczący, zapora, HTML, inny kod) ani błąd serwera. Zgodę wyłącza się dopiero
po zakolejkowaniu jej wycofania: gdy zapis się nie powiedzie, zgoda zostaje włączona, a ponowny
zapis ponawia próbę.

**Przed unieważnieniem klucza albo usunięciem rozszerzenia wycofaj zgodę** i poczekaj, aż
strona ustawień przestanie pokazywać oczekujące wycofania: unieważniony klucz niczego nie
wycofa, a teksty, które brama przekazała do recenzji, zostają tam do końca jej okresu
przechowywania. Menedżer rozszerzeń pilnuje tego sam, ale tylko raz i bez czekania na bramę:

- **Wyłącz** najpierw zatrzymuje wysyłanie zgłoszeń (także w przebiegu zadania cron, który już
  trwa), a potem wysyła wycofanie wszystkiego — jedno żądanie z limitem 10 sekund, najwyżej dwa,
  gdy w tym czasie odpowiedziało zgłoszenie z tekstem. Pyta bramę, gdy zgoda jest włączona, wysłano
  jakikolwiek tekst albo czeka wycofanie. Tekst, który był wtedy w drodze, wycofuje jeszcze raz
  przebieg, który go wysłał, jeśli brama potwierdziła tamto wycofanie; jeśli nie, wycofanie czeka na
  ponowne włączenie rozszerzenia (patrz niżej). Samo ustawienie zgody zostaje takie, jakie było: jeśli była włączona, po
  ponownym włączeniu rozszerzenia teksty z nowych zgłoszeń znów są przekazywane. Aby tak nie było,
  przed wyłączeniem odznacz „Przekazuj tekst do recenzji”.
- **Usuń dane** wysyła wycofanie wszystkiego zawsze, gdy jest klucz — także przy wyłączonej
  zgodzie i bez zapisu o wysłanych tekstach — przed wszystkimi pojedynczymi wycofaniami, zanim
  znikną tabele i klucz.

Żadne z nich nie jest blokowane, gdy brama nie potwierdzi wycofania (brak odpowiedzi, odmowa, tekst
w drodze, wycofanie czekające na wcześniejszy klucz). Rozszerzenie mówi o tym wtedy w komunikacie,
którym menedżer rozszerzeń kończy działanie, w dzienniku błędów phpBB i w konsoli
(`bin/phpbbcli.php`). Po **Wyłącz** wycofanie zostaje w bazie, ale wyłączone rozszerzenie go nie
ponowi: włącz je ponownie i poczekaj na potwierdzenie albo poproś operatora bramy o wycofanie
tekstów. Po **Usuń dane** nikt go już nie ponowi z forum: teksty zostają u recenzenta do końca
jego okresu przechowywania, chyba że wycofa je operator bramy.

## Zadanie cron

Co 5 minut rozszerzenie stosuje tryb awarii do postów, na które werdykt nie nadszedł w
czasie, wysyła posty, które na to czekają (paczkami do 20; po pierwszej odpowiedzi bramy
„poczekaj” — `429`, `503`, brak połączenia — nie wysyła kolejnych paczek), i usuwa własne
wpisy 30 dni po rozstrzygnięciu — także wtedy, gdy ocenianie jest wyłączone w ustawieniach:
z wpisem znika wszystko, co rozszerzenie przechowuje o poście: werdykt bramy z wersją, kategoriami
i sygnałem `wsparcie`, zamaskowany tekst od bramy, oryginał zamaskowanego postu, skróty
(MD5) wysłanego i opublikowanego tekstu, kod błędu oraz stan i czasy oceny. Zgłoszenia błędnych werdyktów (też te z tekstem, który czekał na wysłanie) są usuwane 30 dni po utworzeniu, a
potwierdzone wycofania — 30 dni po potwierdzeniu. Niepotwierdzone wycofanie czeka dalej (próba co
godzinę); bez potwierdzenia kończy się tylko wtedy, gdy nikt już nie może go potwierdzić: gdy brama
nadal nie zna klucza (`401` `brak_klucza`) 30 dni po pierwszej takiej odmowie — każda inna ostatnia
odpowiedź znaczy, że potwierdzenie może jeszcze przyjść — albo 30 dni po zauważeniu, że forum nie ma
już tego klucza (także wtedy, gdy brama odrzuciła go wcześniej). Wycofanie dla klucza, którego forum już nie ma i pod którym nie wysłano żadnego
tekstu, kończy się od razu. Wszystkie trafiają do dziennika błędów jako sama liczba, bez klucza. Zapis,
że pod kluczem wysłano tekst, nie znika po 30 dniach: zostaje do potwierdzenia albo zakończenia
wycofania wszystkiego. Wpisy w dzienniku
moderatorów phpBB (temat postu, decyzja rozszerzenia, sygnał `wsparcie`) i zgłoszenia
rozszerzenia w panelu moderatora (z kopią postu, którą phpBB zachowuje przy każdym
zgłoszeniu) zostają: to rejestry forum, przechowywane według zasad forum. Na forach o małym
ruchu warto uruchamiać cron phpBB z systemu (`bin/phpbbcli.php cron:run`), bo cron
wywoływany odsłonami stron może się opóźniać.

## Wyłączenie

Wyłączone ocenianie oznacza, że rozszerzenie nic nie robi: nowe posty publikują się jak
dawniej, nic nie jest wysyłane do bramy, webhook odpowiada `404` (brama ponawia doręczenie
do końca swojego czasu), a zadanie cron tylko usuwa wpisy rozstrzygnięte ponad 30 dni temu
(patrz „Zadanie cron”) — bez ponowień i bez trybu awarii. Wyjątek: wycofanie zgody (patrz „Zgłaszanie błędnych werdyktów”) jest wysyłane i ponawiane
również przy wyłączonym ocenianiu. Posty,
które czekały na werdykt, zostają w kolejce do zatwierdzenia i rozpatruje je moderator. Po
ponownym włączeniu oceniania w ustawieniach posty, które wciąż czekały na werdykt, są
wysyłane do oceny od nowa, z nowym czasem oczekiwania (nie trafiają od razu do trybu awarii).

To samo dotyczy wyłączenia albo usunięcia rozszerzenia w menedżerze rozszerzeń, z jedną
różnicą: rozszerzenie wyłączone w menedżerze nie działa wcale, więc nie usuwa też swoich
wpisów po 30 dniach — robi to dopiero po ponownym włączeniu, a **Usuń dane** usuwa je od razu
(patrz „Usunięcie rozszerzenia”) — ani nie ponawia wycofań zgody (patrz „Zgłaszanie błędnych
werdyktów”). Gdy wyłączanie zostanie przerwane (np. serwer przerwał żądanie), phpBB nadal ma
rozszerzenie za włączone i posty są oceniane, ale zgłoszenia błędnych werdyktów nie są wysyłane:
każda strona panelu administracji mówi o tym po dwóch minutach. Dokończ wtedy wyłączanie albo
zapisz ustawienia rozszerzenia, żeby używać go dalej. Po ponownym
włączeniu rozszerzenia w menedżerze (bez zmiany ustawienia) zadanie cron wraca do czekających
postów tam, gdzie skończyło: te, których czas oczekiwania minął, obsługuje tryb awarii. Aby
wysłać je od nowa, wyłącz i włącz ocenianie w ustawieniach.

**Wyłączenie forum** (w panelu administracji „Wyłącz forum”, a także forum wyłączone przez
phpBB po przekroczeniu limitu obciążenia) nie zatrzymuje oceniania: otwarte zostaje wyłącznie
doręczenie werdyktu, czyli żądanie `POST` do `app.php/minos/webhook` (przy przyjaznych adresach
URL: `/minos/webhook`); każde inne żądanie — także do innego skryptu forum z tą samą końcówką
adresu, np. `viewtopic.php/minos/webhook` — dostaje stronę „forum wyłączone”, więc werdykty
przychodzą i są stosowane jak decyzje moderatora, a czytelnicy zobaczą ich skutek po ponownym
włączeniu forum. Bez tego phpBB odpowiadałby na doręczenie stroną „forum wyłączone” z kodem
`200`, brama uznałaby werdykt za doręczony, a werdykt by przepadł. Sprawdza to test na
prawdziwym forum phpBB 3.3 (zadanie `phpbb-functional` w CI).

W czasie **aktualizacji phpBB** (katalog `install/` na serwerze) phpBB pokazuje każdemu stronę
„forum wyłączone” i nie dopuszcza do rozszerzenia żadnego żądania. Doręczenie werdyktu dostaje wtedy
tę stronę z kodem `503`, więc brama ponawia je, aż usuniesz katalog `install/`. Ponawia jednak tylko
przez ograniczony czas: przy ustawieniach domyślnych przestaje około 2,5 minuty przed upływem 15 minut
od przyjęcia postu. Gdy aktualizacja trwa dłużej, werdykt nie dochodzi, a post
po czasie oczekiwania obsługuje tryb awarii (fail-closed: zostaje w kolejce dla moderatora). Dlatego
na czas dłuższej aktualizacji wyłącz ocenianie w ustawieniach rozszerzenia: po ponownym włączeniu
czekające posty są wysyłane do bramy od nowa. Gdy aktualizacja wymienia pliki albo wyłącza
rozszerzenia, forum może też odpowiadać błędem `404` lub `5xx`; brama traktuje je tak samo.

## Usunięcie rozszerzenia

Wyłączenie rozszerzenia w menedżerze rozszerzeń (**Wyłącz**) zostawia jego dane: patrz
„Wyłączenie”. Przed wyłączeniem i usunięciem danych rozszerzenie wycofuje zgodę (`wszystkie: true`)
i mówi, gdy brama tego nie potwierdzi: patrz „Zgłaszanie błędnych werdyktów”. **Usuń dane** w menedżerze rozszerzeń cofa migracje rozszerzenia: usuwa jego
tabele (`minos_pending` — z zapisanymi werdyktami i oryginałami zamaskowanych postów, `minos_reports` i `minos_withdrawals` — z kolejkami zgłoszeń i wycofań, `minos_relayed` — z zapisem, pod którymi kluczami wysłano teksty), jego
ustawienia (także klucz i sekret webhooka) i stronę w panelu administracji. Posty, które
czekały w kolejce, zostają w kolejce phpBB dla moderatorów; posty opublikowane z maskowaniem
zostają zamaskowane, a ich oryginałów nie da się już odzyskać z rozszerzenia. Wpisy w
dzienniku moderatorów zostają. Sprawdza to test na żywym forum phpBB 3.3 (zadanie
`phpbb-functional` w CI, opis w `docs/development.md`, „The live board”).

## Ograniczenia

- Poprawki postów opublikowanych po werdykcie (`bezpieczne`, publikacja z maskowaniem)
  albo bez oceny po odpowiedzi `nieocenione` lub odmowie bramy nie są oceniane ponownie.
  Od nowa oceniana jest tylko poprawka postu, który czeka na werdykt albo na który werdykt
  nie nadszedł w czasie oczekiwania (patrz „Tryb awarii”).
- Publikacja z maskowaniem zastępuje tekst postu zwykłym tekstem (bez formatowania), a
  indeks wyszukiwarki phpBB zachowuje słowa z oryginału.
- Domeny linków są ustalane w przybliżeniu (bez pełnej listy sufiksów publicznych).

## Licencja

GPL-2.0 (plik `LICENSE`). Dołączona biblioteka `minos-moderation/client-php` jest na
licencji MIT.
