<?php
// Server tiruan Fonnte untuk uji: mencatat permintaan ke CATAT_FONNTE, tidak mengirim apa pun.
header('Content-Type: application/json');
$t = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if ($t !== 'token-benar') exit(json_encode(['status' => false, 'reason' => 'token invalid']));
if ($_SERVER['REQUEST_URI'] === '/device') exit(json_encode(['status' => true, 'device' => '6281200000000', 'device_status' => 'connect', 'expired' => '31 December 2027', 'name' => 'Toko', 'package' => 'Free', 'quota' => '995']));
if (str_ends_with($_POST['target'] ?? '', '89900000001')) exit(json_encode(['status' => false, 'reason' => 'insufficient quota']));
file_put_contents(getenv('CATAT_FONNTE'), json_encode($_POST) . "\n", FILE_APPEND);
echo json_encode(['status' => true, 'id' => ['1'], 'process' => 'pending', 'target' => [$_POST['target']], 'detail' => 'success! message in queue']);
