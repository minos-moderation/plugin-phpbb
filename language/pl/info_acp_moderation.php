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

// The LOG_ keys are also in info_mcp_moderation.php: the ACP and the MCP each load only their own file.
$lang = array_merge($lang, array(
	'ACP_MINOS_TITLE'    => 'Minos',
	'ACP_MINOS_SETTINGS' => 'Ustawienia moderacji',

	// Shown on every ACP page while the extension is switched on but cannot submit posts.
	'MINOS_NOT_READY_NOTICE'       => 'Minos: ocenianie postów jest włączone, ale rozszerzenie nie może wysyłać postów do oceny (%s). Każdy nowy post od razu obsługuje tryb awarii. Uzupełnij ustawienia: Rozszerzenia → Minos → Ustawienia moderacji.',
	'MINOS_PROBLEM_GATEWAY_URL'    => 'brak poprawnego adresu bramy',
	'MINOS_PROBLEM_API_KEY'        => 'brak poprawnego klucza API',
	'MINOS_PROBLEM_WEBHOOK_SECRET' => 'brak poprawnego sekretu webhooka',

	// Shown on every ACP page after a disabling of the extension that never finished.
	'MINOS_LEAVING_NOTICE'         => 'Minos: wyłączanie rozszerzenia zostało przerwane. phpBB nadal ma je za włączone i posty są oceniane, ale zgłoszenia błędnych werdyktów nie są wysyłane. Dokończ wyłączanie (Dostosowywanie → Zarządzanie rozszerzeniami) albo, aby dalej używać rozszerzenia, zapisz jego ustawienia: Rozszerzenia → Minos → Ustawienia moderacji.',

	'LOG_MINOS_SETTINGS_UPDATED' => '<strong>Zmieniono ustawienia rozszerzenia Minos</strong>',
	'LOG_MINOS_SUPPORT_REPORT_FAILED' => '<strong>Minos: nie udało się zgłosić moderatorom postu z sygnałem wsparcia</strong><br />» post %1$s, kod %2$s; widoczność postu bez zmian, sygnał widać w dzienniku moderatorów',
	'LOG_MINOS_SUPPORT_POST_GONE' => '<strong>Minos: sygnał wsparcia dla postu, którego już nie ma</strong><br />» post %s; usunięto go przed werdyktem, więc nie można go zgłosić moderatorom',
	'LOG_MINOS_SUPPORT_LOST'      => '<strong>Minos: sygnał wsparcia nie dotarł do moderatorów</strong><br />» post %s; werdykt dla tekstu sprzed poprawki postu nie zostanie doręczony ponownie, sprawdź ten post',
	'LOG_MINOS_ROW_FAILED'       => '<strong>Minos: nie udało się obsłużyć postu</strong><br />» krok %1$s, post %2$s; ponowna próba w kolejnym przebiegu zadania cron',
	'LOG_MINOS_WITHDRAWALS_DROPPED' => '<strong>Minos: zapomniano wycofania zgody, których nie da się już wysłać</strong><br />» liczba %1$s, zakres %2$s (klucz odrzucony przez bramę jako nieznany)',
	'LOG_MINOS_WITHDRAWALS_VOID' => '<strong>Minos: zakończono wycofania zgody, które niczego nie obejmowały</strong><br />» liczba %1$s (pod zastąpionym kluczem nie wysłano żadnego tekstu)',
	'LOG_MINOS_GATEWAY_REFUSED'  => '<strong>Minos: brama odrzuciła żądanie</strong><br />» HTTP %1$s, kod %2$s',
	'LOG_MINOS_POST_PUBLISHED'   => '<strong>Minos opublikował post</strong><br />» %s',
	'LOG_MINOS_POST_PUBLISHED_FAIL_OPEN' => '<strong>Minos opublikował post bez oceny (tryb awarii fail-open)</strong><br />» %s',
	'LOG_MINOS_POST_CONFIRMED'   => '<strong>Minos potwierdził post opublikowany wcześniej bez oceny</strong><br />» %s',
	'LOG_MINOS_POST_RETURNED'    => '<strong>Minos cofnął do kolejki post opublikowany wcześniej bez oceny</strong><br />» %s',
	'LOG_MINOS_POST_MASKED'      => '<strong>Minos opublikował post z zamaskowanymi fragmentami</strong><br />» %s',
	'LOG_MINOS_POST_HELD'        => '<strong>Minos zostawił post w kolejce do zatwierdzenia</strong><br />» %s',
	'LOG_MINOS_POST_DELETED'     => '<strong>Minos usunął post (miękko)</strong><br />» %s',
	'LOG_MINOS_POST_LEFT_PUBLISHED' => '<strong>Minos zostawił opublikowany post do decyzji moderatora (potrzebne wsparcie) mimo werdyktu po publikacji</strong><br />» %s',
	'LOG_MINOS_SUPPORT'          => '<strong>Minos: autor może potrzebować wsparcia</strong><br />» %s',
));
