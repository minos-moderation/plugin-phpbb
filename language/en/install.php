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
	'MINOS_INSTALL_PHPBB'  => 'Rozszerzenie Minos wymaga phpBB 3.3.0 lub nowszego.',
	'MINOS_INSTALL_PHP'    => 'Rozszerzenie Minos wymaga PHP 7.4 lub nowszego.',
	'MINOS_INSTALL_CURL'   => 'Rozszerzenie Minos wymaga rozszerzenia PHP cURL.',
	'MINOS_INSTALL_VENDOR' => 'Brakuje katalogu vendor/ rozszerzenia Minos. Zainstaluj paczkę z wydania (plik ZIP), a nie kopię repozytorium.',

	// The extension manager's last message and the error log, when a withdrawal of the consent was not confirmed.
	'MINOS_DISABLED_NOT_WITHDRAWN' => 'Minos: brama nie potwierdziła wycofania zgody na przekazywanie tekstów do recenzji (brak odpowiedzi, odmowa albo tekst był właśnie w drodze). Wyłączone rozszerzenie nie ponowi wycofania. Włącz je ponownie i poczekaj, aż strona ustawień Minos przestanie pokazywać oczekujące wycofania, albo poproś operatora bramy o wycofanie tekstów. Do tego czasu nie unieważniaj klucza i nie usuwaj danych rozszerzenia.',
	'MINOS_DELETED_NOT_WITHDRAWN'  => 'Minos: brama nie potwierdziła wycofania zgody na przekazywanie tekstów do recenzji, a dane rozszerzenia zostały usunięte, więc forum już tego nie ponowi. Jeśli forum przekazywało teksty postów do recenzji, poproś operatora bramy o ich wycofanie, zanim klucz zostanie unieważniony.',
));
