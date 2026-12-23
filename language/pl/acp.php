<?php
/**
 *
 * Minos post moderation. An extension for the phpBB Forum Software package.
 *
 * @copyright (c) 2026 INPERITIA
 * @license GNU General Public License, version 2 (GPL-2.0)
 *
 */

if (!defined('IN_PHPBB'))
{
	exit;
}

if (empty($lang) || !is_array($lang))
{
	$lang = array();
}

$lang = array_merge($lang, array(
	'MINOS_ACP_EXPLAIN'          => 'Minos wysyła nowe posty do bramy Wergiliusz, która ocenia ich treść i odsyła werdykt na adres webhooka tego forum. Na czas oceny post czeka w kolejce do zatwierdzenia. Do bramy trafia wyłącznie tekst postu, przy nowym temacie poprzedzony tytułem i ankietą (pytanie i opcje), a przy odpowiedzi — jej własnym tematem, jeśli autor zmienił domyślny „Re: …” (razem pierwsze 3000 znaków, z cytatami i ich autorami, bez formatowania, z tekstem atrybutów title i alt), liczba linków, do 10 domen, na które prowadzą, i informacja, czy to pierwszy post autora. Nigdy nie są wysyłane dane konta autora (e-mail, adres IP, identyfikator, login); jedyne imiona i nazwy, które trafiają do bramy, to te wpisane w treść postu, np. autorzy cytatów, bo brama ocenia je jako część tekstu.',
	'MINOS_ACP_SAVED'            => 'Ustawienia zostały zapisane.',
	'MINOS_ACP_NOT_READY'        => 'Ocenianie jest włączone, ale rozszerzenie nie może wysyłać postów do oceny (%s). Do czasu uzupełnienia ustawień każdy nowy post od razu obsługuje tryb awarii (fail-closed: czeka na moderatora; fail-open: jest publikowany bez oceny).',
	'MINOS_ACP_OFF'              => 'Ocenianie jest wyłączone: rozszerzenie nic nie robi, a nowe posty publikują się jak dawniej. Najpierw przekaż operatorowi bramy adres webhooka z tej strony: do niego operator wydaje klucz API i sekret webhooka. Potem wpisz je tutaj i włącz ocenianie.',
	'MINOS_ACP_READY'            => 'Rozszerzenie działa: nowe posty są oceniane przed publikacją.',

	'MINOS_ACP_REFUSED'          => 'Ocenianie jest włączone, ale brama odrzuciła ostatnie żądanie (%s): dopóki przyczyna nie ustąpi, nowe posty nie są oceniane i obsługuje je tryb awarii. Wskazówka jest niżej („Ostatni błąd konfiguracji”). Ten komunikat znika po pierwszym przyjętym poście albo po zmianie klucza, adresu bramy lub profilu.',
	'MINOS_ACP_NEW_MEMBERS'      => 'Nowe konta omijają ocenę: posty użytkowników, którzy mają mniej postów niż limit phpBB dla nowych użytkowników (teraz: %d), phpBB w domyślnej konfiguracji sam kieruje do kolejki do zatwierdzenia i Minos ich nie ocenia. Nie ocenia też postów administratorów i moderatorów forum. Działanie rozszerzenia sprawdzaj zwykłym kontem, które osiągnęło już ten limit.',

	'MINOS_SETTINGS'             => 'Ustawienia',
	'MINOS_ENABLED'              => 'Oceniaj nowe posty',
	'MINOS_ENABLED_EXPLAIN'      => 'Wyłączone rozszerzenie nic nie robi: nowe posty publikują się jak dawniej, nic nie jest wysyłane do bramy, a werdykty są odrzucane (webhook odpowiada 404). Posty, które czekały na werdykt, zostają w kolejce do decyzji moderatora; po ponownym włączeniu są wysyłane do oceny od nowa, z nowym czasem oczekiwania.',
	'MINOS_GATEWAY_URL'          => 'Adres bramy',
	'MINOS_GATEWAY_URL_EXPLAIN'  => 'Zwykle https://gateway.wergiliusz.app. Tylko https:// (http:// wyłącznie dla localhost, do testów z atrapą bramy).',
	'MINOS_API_KEY'              => 'Klucz API',
	'MINOS_API_KEY_EXPLAIN'      => 'Klucz wgb2b_… otrzymany od operatora, któremu przekazano adres webhooka z tej strony. Pozostaw puste, aby zachować zapisany klucz. Strona pokazuje tylko jego początek.',
	'MINOS_WEBHOOK_SECRET'       => 'Sekret webhooka',
	'MINOS_WEBHOOK_SECRET_EXPLAIN' => 'Sekret podany jednorazowo razem z kluczem; służy do sprawdzania podpisu werdyktów. Pozostaw puste, aby zachować zapisany sekret.',
	'MINOS_STORED'               => 'Zapisany',
	'MINOS_NOT_STORED'           => 'Brak',
	'MINOS_PROFILE'              => 'Profil oceny',
	'MINOS_PROFILE_EXPLAIN'      => 'Profil musi być dozwolony dla klucza. Profil „Forum dla dzieci i młodzieży” ocenia surowiej.',
	'MINOS_PROFILE_FORUM_ADULT'  => 'Forum dla dorosłych (forum_adult)',
	'MINOS_PROFILE_FORUM_TEEN'   => 'Forum dla dzieci i młodzieży (forum_teen)',
	'MINOS_FAIL_MODE'            => 'Tryb awarii',
	'MINOS_FAIL_MODE_EXPLAIN'    => 'Co zrobić z postem, którego brama nie oceniła: gdy odpowie „nieocenione”, gdy werdykt nie nadejdzie w wyznaczonym czasie albo gdy odrzuci żądanie z powodu konfiguracji. Minos nigdy nie zgaduje werdyktu.',
	'MINOS_FAIL_MODE_FAIL_OPEN'  => 'Publikuj (fail-open)',
	'MINOS_FAIL_MODE_FAIL_CLOSED' => 'Zostaw w kolejce do zatwierdzenia (fail-closed)',
	'MINOS_TIMEOUT'              => 'Czas oczekiwania na werdykt',
	'MINOS_TIMEOUT_EXPLAIN'      => 'W minutach, co najmniej 20, liczone od przyjęcia postu przez bramę (a dla postu, którego brama jeszcze nie przyjęła — od jego wstrzymania). Brama próbuje doręczyć werdykt do chwili krótko przed upływem 15 minut od przyjęcia postu (przy domyślnych ustawieniach bramy około 12 minut); po tym czasie (i zapasie) post obsługuje tryb awarii. Jeśli tryb fail-open opublikował post, a werdykt przyjdzie później, zostanie zastosowany, chyba że moderator zmienił już post; poprawka takiego postu cofa go do kolejki i jest oceniana od nowa.',
	'MINOS_CENSORED'             => 'Werdykt „ocenzurowane”',
	'MINOS_CENSORED_EXPLAIN'     => 'Publikacja zastępuje tekst postu wersją z zamaskowanymi fragmentami (bez formatowania). Post dłuższy niż 3000 znaków zawsze zostaje w kolejce: brama widziała tylko jego początek. Z tego samego powodu werdykt „bezpieczne” dla takiego postu obsługuje tryb awarii.',
	'MINOS_CENSORED_PUBLISH'     => 'Publikuj tekst z zamaskowanymi fragmentami',
	'MINOS_CENSORED_HOLD'        => 'Zostaw w kolejce do zatwierdzenia',
	'MINOS_BLOCKED'              => 'Werdykt „zablokowane”',
	'MINOS_BLOCKED_EXPLAIN'      => 'Usunięcie jest miękkie: moderator może post przywrócić. Post z sygnałem „wsparcie” nigdy nie jest usuwany ani cofany automatycznie: nowy zostaje w kolejce, opublikowany zostaje opublikowany, ze zgłoszeniem dla moderatorów.',
	'MINOS_BLOCKED_HOLD'         => 'Zostaw w kolejce do zatwierdzenia',
	'MINOS_BLOCKED_DELETE'       => 'Usuń miękko',
	'MINOS_FORUMS'               => 'Fora',
	'MINOS_FORUMS_EXPLAIN'       => 'Fora, w których nowe posty są oceniane. Bez zaznaczenia: wszystkie fora.',
	'MINOS_ALL_FORUMS'           => 'Teraz: wszystkie fora.',
	'MINOS_GROUPS'               => 'Grupy użytkowników',
	'MINOS_GROUPS_EXPLAIN'       => 'Oceniane są posty członków zaznaczonych grup (wystarczy jedna z nich); posty pozostałych użytkowników publikują się jak dawniej, bez wysyłania do bramy. Bez zaznaczenia: wszystkie grupy. Wybieraj grupy, z których użytkownik nie wystąpi sam: specjalne, zamknięte i ukryte; z grupy otwartej członek może sam wystąpić w swoim panelu i od tej chwili pisać bez oceny (takie grupy są oznaczone na liście). Posty administratorów i moderatorów forum nie są oceniane nigdy, a posty, które phpBB i tak kieruje do kolejki (użytkownik bez uprawnienia „może pisać bez zatwierdzania”, w domyślnej konfiguracji phpBB m.in. nowo zarejestrowani), rozpatruje moderator bez oceny Minosa — niezależnie od tego ustawienia.',
	'MINOS_ALL_GROUPS'           => 'Teraz: wszystkie grupy.',
	'MINOS_GROUP_OPEN'           => '%s (grupa otwarta: członek może sam z niej wystąpić)',

	'MINOS_WEBHOOK'              => 'Adres webhooka',
	'MINOS_WEBHOOK_EXPLAIN'      => 'Przekaż ten adres operatorowi bramy przy rejestracji klucza. Musi być publicznym adresem https:// w domenie forum; brama nie wysyła werdyktów na adresy IP ani przez przekierowania.',

	'MINOS_PAUSE_LIMIT'          => 'Dzienny limit zapytań klucza jest wyczerpany do %s. Do tego czasu rozszerzenie nie wysyła postów do bramy, a post, którego czas oczekiwania na werdykt kończy się wcześniej, od razu trafia do trybu awarii (fail-closed: czeka na moderatora; fail-open: jest publikowany bez oceny). Zapisz ustawienia (np. po zmianie klucza albo adresu bramy), aby spróbować od razu: następny post zostanie wysłany.',
	'MINOS_PAUSE_OVERLOAD'       => 'Brama jest przeciążona i nie przyjmuje postów do %s. Posty czekają i są wysyłane ponownie; post, którego brama nie przyjmie w czasie oczekiwania na werdykt, trafia do trybu awarii (fail-closed: czeka na moderatora; fail-open: jest publikowany bez oceny). Zapisz ustawienia (np. po zmianie klucza albo adresu bramy), aby spróbować od razu: następny post zostanie wysłany.',
	'MINOS_PAUSE_KEY'            => 'Klucz wyczerpał chwilowo limit zapytań (na minutę albo zapytań w toku). Do %s rozszerzenie nie wysyła postów do bramy: czekają w kolejce i wyśle je zadanie cron; post, którego brama nie przyjmie w czasie oczekiwania na werdykt, trafia do trybu awarii (fail-closed: czeka na moderatora; fail-open: jest publikowany bez oceny). Zapisz ustawienia (np. po zmianie klucza albo adresu bramy), aby spróbować od razu: następny post zostanie wysłany.',
	'MINOS_PAUSE_UNAVAILABLE'    => 'Brama jest chwilowo niedostępna (odpowiedź 503 albo brak połączenia). Do %s rozszerzenie nie wysyła postów do bramy: czekają w kolejce i wyśle je zadanie cron; post, którego brama nie przyjmie w czasie oczekiwania na werdykt, trafia do trybu awarii (fail-closed: czeka na moderatora; fail-open: jest publikowany bez oceny). Zapisz ustawienia (np. po zmianie klucza albo adresu bramy), aby spróbować od razu: następny post zostanie wysłany.',
	'MINOS_PAUSE_KEYSTORE'       => 'Magazyn kluczy bramy jest chwilowo niedostępny (kod: %2$s). Klucz nie jest unieważniony i zostaje zapisany: to przerwa po stronie bramy, nie błąd konfiguracji. Do %1$s rozszerzenie nie wysyła postów do bramy: czekają w kolejce i wyśle je zadanie cron tym samym kluczem; post, którego brama nie przyjmie w czasie oczekiwania na werdykt, trafia do trybu awarii (fail-closed: czeka na moderatora; fail-open: jest publikowany bez oceny).',
	'MINOS_PAUSE_FOREIGN'        => 'Pod adresem bramy odpowiedziało coś innego niż brama (odpowiedź 2xx inna niż 202, np. strona logowania serwera pośredniczącego), więc posty nie zostały przyjęte. Sprawdź adres bramy. Do %s rozszerzenie nie wysyła postów do bramy: czekają w kolejce i wyśle je zadanie cron; post, którego brama nie przyjmie w czasie oczekiwania na werdykt, trafia do trybu awarii (fail-closed: czeka na moderatora; fail-open: jest publikowany bez oceny). Zapisz ustawienia (np. po zmianie adresu bramy), aby spróbować od razu: następny post zostanie wysłany.',

	'MINOS_CONSENT_LEGEND'       => 'Zgłaszanie błędnych werdyktów',
	'MINOS_CONSENT_INTRO'        => 'Gdy moderator przywróci post, który brama zablokowała, albo ukryje post, który brama przepuściła, rozszerzenie zgłasza to bramie jako błędny werdykt. Zgłoszenie zawiera wyłącznie identyfikator postu (phpbb:NUMER), etykietę werdyktu, etykietę po decyzji moderatora i profil oceny — liczby, nie treść. Nigdy nie zawiera danych konta autora ani moderatora.',
	'MINOS_CONSENT'              => 'Przekazuj tekst do recenzji',
	'MINOS_CONSENT_EXPLAIN'      => 'Domyślnie wyłączone. Po włączeniu do zgłoszenia dołączany jest tekst postu w takiej postaci, w jakiej został oceniony (pierwsze 3000 znaków, razem z tytułem tematu i ankietą), wysyłany do bramy Wergiliusz, która przekazuje go do ręcznej recenzji przez człowieka; brama niczego z niego nie zachowuje. Bez tej zgody zgłoszenie zawiera tylko etykiety i liczby. Wyłączenie zgody cofa ją: rozszerzenie wysyła do bramy wycofanie wszystkich zgłoszeń i ponawia je, aż brama je potwierdzi, także gdy ocenianie jest wyłączone; tekst, który czekał w zgłoszeniu, jest usuwany. Tekst, który brama już przekazała do recenzji, zostaje tam do końca jej okresu przechowywania, jeśli wycofanie nie dotrze (np. po unieważnieniu klucza).',
	'MINOS_TEXT_LOST'            => 'Brama policzyła zgłoszenie, ale recenzja odrzuciła przekazany tekst (ostatnio: %s). Zgodny z ustawieniem tekst został utracony i nie będzie wysyłany ponownie.',
	'MINOS_WITHDRAWAL_OTHER_KEY' => 'Wycofanie zgody czeka na klucz, pod którym wysłano tekst: klucz brama wycofuje tylko własne zgłoszenia, więc wycofanie nie zostanie wysłane pod obecnym kluczem. Przywróć poprzedni klucz, a wycofanie zostanie wysłane i potwierdzone. Jeśli nie wróci przez 30 dni od zmiany, wycofanie kończy się bez potwierdzenia, a teksty zostają u recenzenta do końca jego okresu przechowywania, chyba że usunie je operator bramy.',
	'MINOS_WITHDRAWAL_KEY_REVOKED' => 'Brama odrzuciła poprzedni klucz (brak_klucza): wycofanie zgody wysłanych pod nim tekstów nie może zostać potwierdzone pod żadnym kluczem. Skontaktuj się z operatorem bramy, żeby wycofał te teksty u recenzenta; wpis znika z forum po 30 dniach.',
	'MINOS_REPORTS_WAIT'         => 'Zgłoszenia czekające na wysłanie do bramy: %1$d; wycofania zgody czekające na potwierdzenie bramy: %2$d. Rozszerzenie ponawia je, aż brama odpowie; wycofania także przy wyłączonym ocenianiu.',

	'MINOS_LAST_ERROR'           => 'Ostatni błąd konfiguracji',
	'MINOS_LAST_ERROR_EXPLAIN_OCENY' => 'Brama odrzuciła żądanie, a posty obsłużono zgodnie z trybem awarii. Wpis jest też w dzienniku błędów. Ten komunikat znika po pierwszym przyjętym poście albo po zmianie klucza, adresu bramy lub profilu.',
	'MINOS_LAST_ERROR_EXPLAIN_ZGLOSZENIA' => 'Brama odrzuciła zgłoszenie błędnego werdyktu; nie będzie wysyłane ponownie. Wpis jest też w dzienniku błędów. Ten komunikat znika po następnym przyjętym zgłoszeniu albo po zapisaniu ustawień.',
	'MINOS_LAST_ERROR_EXPLAIN_WYCOFANIE' => 'Brama odrzuciła wycofanie zgody; rozszerzenie wysyła je ponownie co godzinę. Wpis jest też w dzienniku błędów. Ten komunikat znika po potwierdzeniu wycofania.',

	'MINOS_SIGNATURE_REJECTED'   => 'Webhook odrzucił doręczenia z nieprawidłowym podpisem (od ostatniego przyjętego doręczenia: %1$d, ostatnie: %2$s). %3$s Dopóki podpis się nie zgadza, werdykty bramy nie są stosowane, a posty po czasie oczekiwania obsługuje tryb awarii. Brama dostaje zawsze odpowiedź 401, bez powodu. Komunikat znika po pierwszym doręczeniu z poprawnym podpisem albo po zapisaniu nowego sekretu; takie doręczenie może też wysłać ktoś inny niż brama, kto zna adres webhooka.',
	'MINOS_SIGNATURE_MISMATCH'   => 'Podpis nie pasuje do sekretu webhooka zapisanego w ustawieniach: sprawdź, czy wpisany sekret jest dokładnie tym, który operator bramy podał razem z kluczem.',
	'MINOS_SIGNATURE_STALE'      => 'Czas podpisu różni się od zegara serwera forum o ponad 5 minut: sprawdź zegar serwera (synchronizację czasu, np. NTP).',
	'MINOS_SIGNATURE_MALFORMED'  => 'Doręczenie nie miało poprawnego nagłówka podpisu X-Wergiliusz-Podpis: nie pochodzi od bramy albo serwer pośredniczący przed forum usunął lub zmienił ten nagłówek.',

	'MINOS_STATS'                => 'Ostatnie 7 dni',
	'MINOS_STATS_EXPLAIN'        => 'Liczone z zapisów rozszerzenia na tym forum, bez treści postów i bez dodatkowych zapytań do bramy: czas od przyjęcia postu przez bramę (odpowiedź 202) do doręczenia werdyktu oraz werdykty doręczone w ostatnich 7 dniach.',
	'MINOS_STATS_WAIT'           => 'Czas do werdyktu: mediana (P50) %1$s, P95 %2$s (z %3$d werdyktów).',
	'MINOS_STATS_VERDICTS'       => 'Werdykty: bezpieczne — %1$d, ocenzurowane — %2$d, zablokowane — %3$d, nieocenione — %4$d. Bez werdyktu w czasie oczekiwania: %5$d.',
	'MINOS_STATS_EMPTY'          => 'Brak werdyktów z ostatnich 7 dni.',
	'MINOS_DURATION_S'           => '%d s',
	'MINOS_DURATION_MIN'         => '%1$d min %2$d s',
	'MINOS_DURATION_H'           => '%1$d h %2$d min',

	'MINOS_RECENT'               => 'Ostatnio oceniane posty',
	'MINOS_RECENT_EXPLAIN'       => 'Oczekujące na werdykt: %1$d, w kolejce do zatwierdzenia: %2$d. Wpisy są usuwane 30 dni po rozstrzygnięciu.',
	'MINOS_RECENT_EMPTY'         => 'Brak postów.',
	'MINOS_COL_POST'             => 'Post',
	'MINOS_COL_TIME'             => 'Wysłany',
	'MINOS_COL_STATUS'           => 'Stan',
	'MINOS_COL_VERDICT'          => 'Werdykt',
	'MINOS_COL_CATEGORIES'       => 'Kategorie',
	'MINOS_COL_ERROR'            => 'Kod błędu',
	'MINOS_SUPPORT'              => 'potrzebne wsparcie',
	'MINOS_TRUNCATED'            => 'wpis dłuższy niż 3000 znaków — oceniono początek',
	'MINOS_MASK_MANUAL'          => 'zamaskowany tekst wymaga ręcznego zastosowania',
	'MINOS_MASKED_TEXT'          => 'Tekst zamaskowany przez bramę',
	'MINOS_OPEN_IN_MCP'          => 'Otwórz w panelu moderatora',

	'MINOS_STATUS_QUEUED'        => 'Do wysłania',
	'MINOS_STATUS_PENDING'       => 'W ocenie',
	'MINOS_STATUS_RECEIVED'      => 'Werdykt odebrany',
	'MINOS_STATUS_PUBLISHED'     => 'Opublikowany',
	'MINOS_STATUS_PUBLISHED_FAIL_OPEN' => 'Opublikowany bez oceny (fail-open)',
	'MINOS_STATUS_MASKED'        => 'Opublikowany z maskowaniem',
	'MINOS_STATUS_HELD'          => 'W kolejce do zatwierdzenia',
	'MINOS_STATUS_DELETED'       => 'Usunięty (miękko)',
	'MINOS_STATUS_SUPERSEDED'    => 'Rozstrzygnięty przez moderatora',

	'MINOS_ERROR_GATEWAY_URL'    => 'Adres bramy musi zaczynać się od https:// (http:// tylko dla localhost) i nie może zawierać danych logowania, parametrów ani kotwicy.',
	'MINOS_ERROR_KEY_RELAYED'    => 'Nie zmieniono klucza: pod obecnym kluczem wysłano do bramy tekst za zgodą forum, a jego wycofanie nie zostało jeszcze potwierdzone. Klucz wycofuje tylko własne zgłoszenia. Najpierw wyłącz zgodę, poczekaj, aż brama potwierdzi wycofanie (powiadomienie o oczekujących wycofaniach zniknie), i dopiero wtedy zmień klucz. Jeśli klucz unieważniono, nowy wpiszesz, gdy tylko brama pod zapisanym adresem odrzuci stary (brak_klucza) przy najbliższym poście, zgłoszeniu albo wycofaniu; jeśli zmieniasz też adres bramy, najpierw zapisz sam adres.',
	'MINOS_ERROR_API_KEY'        => 'Klucz API ma postać wgb2b_… (litery, cyfry, „_” i „-”).',
	'MINOS_ERROR_WEBHOOK_SECRET' => 'Sekret webhooka to od 16 do 255 widocznych znaków ASCII, bez spacji.',
	'MINOS_ERROR_CHOICE'         => 'Wybrano nieznaną wartość jednego z ustawień.',
	'MINOS_ERROR_TIMEOUT'        => 'Czas oczekiwania musi mieścić się w przedziale od 20 do 1440 minut.',
	'MINOS_ERROR_GROUPS'         => 'Wybrano grupę, której nie ma na forum.',

	'MINOS_REFUSAL_BRAK_KLUCZA'         => 'Brama nie zna tego klucza API. Sprawdź klucz.',
	'MINOS_REFUSAL_NIE_TA_POWIERZCHNIA' => 'Ten klucz nie jest kluczem B2B. Poproś operatora o klucz wgb2b_….',
	'MINOS_REFUSAL_BRAK_WEBHOOKA'       => 'Klucz nie ma działającego adresu webhooka. Przekaż operatorowi adres webhooka z tej strony.',
	'MINOS_REFUSAL_PROFIL_NIEDOZWOLONY' => 'Klucz nie obejmuje wybranego profilu oceny.',
	'MINOS_REFUSAL_NIE_ZNALEZIONO'      => 'Pod tym adresem brama nie przyjmuje postów. Sprawdź adres bramy.',
	'MINOS_REFUSAL_REDIRECT'            => 'Brama odpowiedziała przekierowaniem. Sprawdź adres bramy.',
	'MINOS_REFUSAL_OTHER'               => 'Brama odrzuciła żądanie. Zgłoś kod operatorowi bramy.',
));
