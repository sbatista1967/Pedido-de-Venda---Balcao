<?php
$conn = new mysqli('127.0.0.1', 'root', 'Neologica@100', 'neocom3');

if ($conn->connect_error) {
    die("Erro de conexão: " . $conn->connect_error);
}
echo "✅ Conectado com sucesso ao banco neocom3!";
$conn->close();
?>
