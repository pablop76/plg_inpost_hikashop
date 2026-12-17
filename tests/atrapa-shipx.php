<?php
/**
 * Atrapa API ShipX dla tests/run.php, uruchamiana wbudowanym serwerem PHP na 127.0.0.1.
 *
 * Odpowiada tym, co test zapisał w odpowiedz.json (kod HTTP i treść), a otrzymane żądanie
 * (metoda, adres, nagłówki, treść) zapisuje w zadanie.json. Katalog podaje zmienna INPOST_ATRAPA.
 */

$katalog = (string) getenv('INPOST_ATRAPA');

file_put_contents($katalog . '/zadanie.json', json_encode([
    'metoda'   => $_SERVER['REQUEST_METHOD'],
    'adres'    => $_SERVER['REQUEST_URI'],
    'naglowki' => array_change_key_case(getallheaders(), CASE_LOWER),
    'tresc'    => file_get_contents('php://input'),
]));

$odpowiedz = json_decode((string) @file_get_contents($katalog . '/odpowiedz.json'), true) ?: ['kod' => 500, 'tresc' => ''];

http_response_code((int) $odpowiedz['kod']);
echo $odpowiedz['tresc'];
