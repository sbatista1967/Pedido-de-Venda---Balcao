<?php
header('Content-Type: application/json; charset=utf-8');

$dbHost = '127.0.0.1';
$dbUser = 'root';
$dbPass = 'Neologica@100';
$dbName = 'neocom3';

$conn = new mysqli($dbHost, $dbUser, $dbPass, $dbName);
if ($conn->connect_error) {
    echo json_encode(['status'=>'erro','msg'=>'Conexão falhou']);
    exit;
}

$cod = trim($_GET['cod'] ?? '');
if ($cod === '') {
    echo json_encode(['status'=>'erro','msg'=>'Código vazio']);
    exit;
}

$stmt = $conn->prepare("SELECT codprod, descprod FROM produto WHERE codprod = ?");
$stmt->bind_param("s", $cod);
$stmt->execute();
$res = $stmt->get_result();

if ($row = $res->fetch_assoc()) {
    echo json_encode(['status'=>'ok','codprod'=>$row['codprod'],'descprod'=>$row['descprod']]);
} else {
    echo json_encode(['status'=>'nao_encontrado']);
}
