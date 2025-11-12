<?php
$dbHost = '127.0.0.1';
$dbUser = 'root';
$dbPass = 'Neologica@100';
$dbName = 'neocom3';

$conn = new mysqli($dbHost, $dbUser, $dbPass, $dbName);
if ($conn->connect_error) die("Erro: " . $conn->connect_error);
$conn->set_charset('utf8');

$filtro = trim($_GET['filtro'] ?? '');

// Consulta principal: busca por número do pedido, cliente (RazSoc) ou status
$sql = "
SELECT 
    p.NumPedido,
    p.CodPessoa,
    ps.RazSoc AS Cliente,
    DATE_FORMAT(p.DtPedido, '%d/%m/%Y') AS Data,
    p.SitPedido,
    COALESCE(SUM(i.VlTotItem), 0) AS Total
FROM 
    pedido p
    LEFT JOIN pessoa ps ON p.CodPessoa = ps.CodPessoa
    LEFT JOIN peditem i ON p.CodEmp = i.CodEmp AND p.NumPedido = i.NumPedido
WHERE 
    p.CodEmp = '138'
";

if ($filtro !== '') {
    $like = '%' . $conn->real_escape_string($filtro) . '%';
    $sql .= " AND (
        p.NumPedido LIKE '$like' 
        OR ps.RazSoc LIKE '$like'
        OR p.SitPedido LIKE '$like'
    )";
}

$sql .= "
GROUP BY 
    p.NumPedido, p.CodPessoa, ps.RazSoc, p.DtPedido, p.SitPedido
ORDER BY 
    p.NumPedido DESC
LIMIT 200
";

$result = $conn->query($sql);
?>
<!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<title>Seleção de Pedidos</title>
<style>


body { font-family: Arial, sans-serif; margin: 10px; background: #f9f9f9; }
h3 { margin: 0 0 10px; }
input { padding: 6px; width: 320px; font-size: 13px; }
button { padding: 6px 12px; }
table { width: 100%; border-collapse: collapse; margin-top: 10px; font-size: 13px; }
th, td { border: 1px solid #ccc; padding: 6px; text-align: left; }
th { background: #eee; }
tr:hover { background: #dfefff; cursor: pointer; }
tfoot td { font-weight: bold; background: #f3f3f3; }
</style>
</head>
<body>
<h3>Consulta de Pedidos</h3>





<form method="get">
  <input name="filtro" placeholder="Buscar por número, cliente ou status..." value="<?=htmlspecialchars($filtro)?>">
  <button type="submit">Filtrar</button>
</form>

<table>
<thead>
<tr>
  <th style="width:80px;">Pedido</th>
  <th>Cliente</th>
  <th style="width:100px;">Data</th>
  <th style="width:100px;">Status</th>
  <th style="width:100px; text-align:right;">Total (R$)</th>
</tr>
</thead>
<tbody>
<?php if ($result && $result->num_rows > 0): ?>
  <?php while ($row = $result->fetch_assoc()): ?>
  <tr onclick="selecionar('<?=htmlspecialchars($row['NumPedido'])?>')">
    <td><?=htmlspecialchars($row['NumPedido'])?></td>
    <td><?=htmlspecialchars($row['Cliente'])?></td>
    <td><?=htmlspecialchars($row['Data'])?></td>
    <td><?=htmlspecialchars($row['SitPedido'])?></td>
    <td style="text-align:right;"><?=number_format((float)$row['Total'], 2, ',', '.')?></td>
  </tr>
  <?php endwhile; ?>
<?php else: ?>
  <tr><td colspan="5" style="text-align:center;">Nenhum pedido encontrado.</td></tr>
<?php endif; ?>
</tbody>
</table>

<script>
function selecionar(numPedido) {
  if (window.opener && !window.opener.closed) {
    window.opener.selecionarPedido(numPedido);
    window.close();
  }
}
document.querySelector('[name="filtro"]').focus();
</script>
</body>
</html>
