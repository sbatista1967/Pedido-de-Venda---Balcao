<?php
// popup_pessoa.php
// Consulta de clientes (tabela pessoa) com filtro multi-campos
// Retorna para a janela principal via window.opener.selecionarPessoa(cod, razsoc)

$dbHost = '127.0.0.1';
$dbUser = 'root';
$dbPass = 'Neologica@100';
$dbName = 'neocom3';

$conn = new mysqli($dbHost, $dbUser, $dbPass, $dbName);
if ($conn->connect_error) die("Erro conexão: " . $conn->connect_error);
$conn->set_charset('utf8');

// Filtro único (q) — se vier "filtro" mantém compatibilidade com a tela principal
$q = trim($_GET['q'] ?? ($_GET['filtro'] ?? ''));
$q_like = '%' . $q . '%';

$sql = "
  SELECT CodPessoa, RazSoc, ApelPessoa, CNPJ, InscEst
  FROM pessoa
  WHERE 1=1
";

$params = [];
$types  = '';

if ($q !== '') {
  $sql .= " AND (
    CodPessoa LIKE ? OR
    RazSoc    LIKE ? OR
    ApelPessoa LIKE ? OR
    CNPJ      LIKE ? OR
    InscEst   LIKE ?
  )";
  for ($i=0; $i<5; $i++) { $params[] = $q_like; $types .= 's'; }
}

$sql .= " ORDER BY RazSoc LIMIT 200";

$stmt = $conn->prepare($sql);
if (!$stmt) die("Erro prepare: ".$conn->error);
if (!empty($params)) $stmt->bind_param($types, ...$params);
$stmt->execute();
$result = $stmt->get_result();
?>
<!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<title>Consulta de Clientes</title>
<meta name="viewport" content="width=device-width,initial-scale=1">
<style>
  :root{ --bg:#fff; --muted:#666; --line:#ddd; --hover:#f0f6ff; --accent:#0d6efd;}
  *{box-sizing:border-box}
  body{font-family:"Segoe UI",Arial,sans-serif;margin:10px;background:#f6f8fb;color:#222;}
  .wrap{background:#fff;border-radius:8px;box-shadow:0 1px 3px rgba(0,0,0,.1);padding:10px;}
  h3{margin:0 0 8px;}
  .bar{display:flex;gap:6px;align-items:center;flex-wrap:wrap}
  .bar input[type="text"]{flex:1;border:1px solid #ccc;border-radius:6px;padding:8px;height:34px}
  .bar button{height:34px;border:none;border-radius:6px;background:var(--accent);color:#fff;padding:0 12px;cursor:pointer}
  .bar .muted{font-size:12px;color:var(--muted)}
  table{width:100%;border-collapse:collapse;margin-top:10px;font-size:13px;table-layout:fixed}
  th,td{padding:8px;border-bottom:1px solid var(--line);vertical-align:middle}
  th{background:#f3f3f3;text-align:left}
  tr{cursor:pointer}
  tr:hover{background:var(--hover)}
  td:nth-child(1){width:120px} /* Código */
  td:nth-child(3){width:140px} /* Apelido */
  td:nth-child(4){width:140px} /* CNPJ */
  td:nth-child(5){width:120px} /* IE */
  .tip{margin-top:6px;color:#666;font-size:12px}
  .count{font-size:12px;color:#555}
  @media (max-width:720px){
    td:nth-child(4), td:nth-child(5){display:none}
  }
</style>
</head>
<body>
<div class="wrap">
  <h3>Consulta de Clientes</h3>
  <form class="bar" method="get" onsubmit="return subm();">
    <input id="q" name="q" type="text" placeholder="Pesquisar por Código, Razão Social, Apelido, CNPJ ou IE" value="<?=htmlspecialchars($q)?>">
    <button type="submit">Filtrar</button>
    <span class="count">
      <?php
        $n = $result ? $result->num_rows : 0;
        echo $n . " registro" . ($n==1 ? "" : "s") . " (máx. 200)";
      ?>
    </span>
  </form>

  <table id="tbl">
    <thead>
      <tr>
        <th>Código</th>
        <th>Razão Social</th>
        <th>Apelido</th>
        <th>CNPJ</th>
        <th>IE</th>
      </tr>
    </thead>
    <tbody>
    <?php if($result): while($row = $result->fetch_assoc()): 
      $cod = $row['CodPessoa'] ?? '';
      $raz = $row['RazSoc'] ?? '';
      $ape = $row['ApelPessoa'] ?? '';
      $cnp = $row['CNPJ'] ?? '';
      $ie  = $row['InscEst'] ?? '';
    ?>
      <tr tabindex="0"
          onclick="sel('<?=htmlspecialchars($cod, ENT_QUOTES)?>','<?=htmlspecialchars(addslashes($raz), ENT_QUOTES)?>')"
          onkeydown="if(event.key==='Enter'){sel('<?=htmlspecialchars($cod, ENT_QUOTES)?>','<?=htmlspecialchars(addslashes($raz), ENT_QUOTES)?>')}">
        <td><?=htmlspecialchars($cod)?></td>
        <td><?=htmlspecialchars($raz)?></td>
        <td><?=htmlspecialchars($ape)?></td>
        <td><?=htmlspecialchars($cnp)?></td>
        <td><?=htmlspecialchars($ie)?></td>
      </tr>
    <?php endwhile; endif; ?>
    </tbody>
  </table>

  <div class="tip">Dicas: <b>Enter</b> seleciona · <b>ESC</b> fecha · <b>F4</b> abre pela tela principal.</div>
</div>

<script>
  // Mantém foco no filtro ao abrir
  window.addEventListener('load', ()=> {
    const q = document.getElementById('q');
    q.focus(); q.select();
    // Se houver só um resultado, permitir Enter no input para selecionar o primeiro
    q.addEventListener('keydown', (e)=>{
      if(e.key==='Enter'){
        const first = document.querySelector('#tbl tbody tr');
        if(first){ e.preventDefault(); first.click(); }
      }
    });
  });

  // Teclas globais
  document.addEventListener('keydown', (e)=>{
    if(e.key==='Escape'){ window.close(); }
  });

  function subm(){ // submit do filtro
    const v = document.getElementById('q').value.trim();
    // Apenas deixa submeter (GET normal); sem AJAX para simplificar igual popup_produtos
    return true;
  }

  function sel(cod, raz){
    try{
      if(window.opener && !window.opener.closed && typeof window.opener.selecionarPessoa === 'function'){
        window.opener.selecionarPessoa(cod, raz);
      }
    }catch(e){ console.warn('Falha ao retornar ao opener:', e); }
    window.close();
  }
</script>
</body>
</html>
