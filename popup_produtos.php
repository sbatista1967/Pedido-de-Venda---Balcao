<?php
$dbHost = '127.0.0.1';
$dbUser = 'root';
$dbPass = 'Neologica@100';
$dbName = 'neocom3';

$conn = new mysqli($dbHost, $dbUser, $dbPass, $dbName);
if ($conn->connect_error) die("Erro: " . $conn->connect_error);
$conn->set_charset('utf8');

$filtro  = trim($_GET['filtro'] ?? '');
$codMerc = trim($_GET['mercado'] ?? '');
$debug   = isset($_GET['debug']) && $_GET['debug']=='1';

$like = "%$filtro%";
?>
<!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<title>Seleção de Produtos</title>
<style>
body {
  font-family: Arial, sans-serif;
  margin: 10px;
  background-color: #fafafa;
}

input, button {
  padding: 6px;
  font-size: 14px;
}

table {
  width: 100%;
  border-collapse: collapse;
  margin-top: 10px;
  font-size: 13px;
}

th, td {
  border: 1px solid #ccc;
  padding: 6px;
}

th {
  background: #eee;
  position: sticky;
  top: 0;
  z-index: 10;
}

tr:nth-child(even) {
  background-color: #f9f9f9;
}

tr:nth-child(odd) {
  background-color: #ffffff;
}

tr:hover {
  background: #dfefff;
  cursor: pointer;
}

td {
  text-align: left;
}

td.num {
  text-align: right;
}

small {
  color: #666;
}

.debug {
  font-size: 12px;
  color: #666;
}

.produto-linha.selecionado {
  background-color: #cfe9ff !important;
}

#fatorInfo {
  font-size: 14px;
  color: #333;
  background: #f4f4f4;
  padding: 4px 10px;
  margin-top: -8px;
  border: 1px solid #ccc;
  border-radius: 6px;
  display: inline-block;
}

#msgAviso {
  position: fixed;
  bottom: 10px;
  right: 10px;
  background: #ffefc0;
  border: 1px solid #e0b000;
  color: #333;
  padding: 8px 12px;
  border-radius: 8px;
  box-shadow: 0 2px 6px rgba(0, 0, 0, 0.15);
  font-size: 13px;
  z-index: 9999;
  display: none;
}
</style>
</head>
<body>
<h3>
  Selecione um Produto
  <?php
  $fatorPrecoInfo = 1;
  if ($codMerc !== '') {
      $rF = $conn->prepare("SELECT COALESCE(FatorPreco,1) AS FatorPreco FROM mercado WHERE CodMerc=?");
      $rF->bind_param("s", $codMerc);
      $rF->execute();
      $resF = $rF->get_result()->fetch_assoc();
      $fatorPrecoInfo = (float)$resF['FatorPreco'];
  ?>
    <span id="fatorInfo">Fator de Preço: <b><?= number_format($fatorPrecoInfo, 4, ',', '.') ?></b></span>
  <?php } ?>
</h3>

<form method="get">
  <input name="filtro" placeholder="Buscar..." value="<?=htmlspecialchars($filtro, ENT_QUOTES)?>">
  <input type="hidden" name="mercado" value="<?=htmlspecialchars($codMerc, ENT_QUOTES)?>">
  <label><input type="checkbox" name="debug" value="1" <?= $debug ? 'checked' : '' ?>> Debug</label>
  <button type="submit">Filtrar</button>
</form>

<?php
if ($codMerc === '') {
    echo "<p style='color:red'>⚠️ Nenhum mercado informado. Popup precisa receber ?mercado=X na URL.</p>";
} else {
    // Consulta com subqueries e fator aplicado
    $sql = "
        SELECT 
            p.CodProd,
            p.DescProd,
            m.CodLista,
            COALESCE(m.FatorPreco,1) AS FatorPreco,
            (
                SELECT pr0.Preco FROM precos pr0
                WHERE pr0.CodLista = m.CodLista
                  AND pr0.CodProd = p.CodProd
                  AND (pr0.DataValidade IS NULL OR DATE(pr0.DataValidade) >= CURDATE())
                ORDER BY pr0.DataValidade DESC
                LIMIT 1
            ) AS PrecoOriginal,
            (
                SELECT pr0.PrecoMin FROM precos pr0
                WHERE pr0.CodLista = m.CodLista
                  AND pr0.CodProd = p.CodProd
                  AND (pr0.DataValidade IS NULL OR DATE(pr0.DataValidade) >= CURDATE())
                ORDER BY pr0.DataValidade DESC
                LIMIT 1
            ) AS PrecoMin,
            (
                SELECT pr0.DataValidade FROM precos pr0
                WHERE pr0.CodLista = m.CodLista
                  AND pr0.CodProd = p.CodProd
                  AND (pr0.DataValidade IS NULL OR DATE(pr0.DataValidade) >= CURDATE())
                ORDER BY pr0.DataValidade DESC
                LIMIT 1
            ) AS DataValidade
        FROM produto AS p
        LEFT JOIN mercado AS m ON m.CodMerc = ?
        WHERE (p.CodProd LIKE ? OR p.DescProd LIKE ?)
        ORDER BY p.DescProd
        LIMIT 200
    ";

    $stmt = $conn->prepare($sql);
    $stmt->bind_param("sss", $codMerc, $like, $like);
    $stmt->execute();
    $result = $stmt->get_result();
?>
    <table>
    <thead>
    <tr>
      <th>Código</th>
      <th>Descrição</th>
      <th class="num">Preço Final</th>
      <th class="num">Preço Original</th>
      <th class="num">Preço Mínimo</th>
      <th class="num">Data Validade</th>
    </tr>
    </thead>
    <tbody>
    <?php while($row = $result->fetch_assoc()):
        $fator = isset($row['FatorPreco']) ? (float)$row['FatorPreco'] : 1.0;
        $precoOrig = $row['PrecoOriginal'] !== null ? (float)$row['PrecoOriginal'] : null;
        $precoMin  = $row['PrecoMin'] !== null ? (float)$row['PrecoMin'] : 0;
        $dataVal   = $row['DataValidade'] ?? '';

        $precoAplicar = 0.00;
        $msgAviso = '';

        if ($precoOrig !== null && $precoOrig > 0) {
            if ($precoMin > 0 && $precoOrig < $precoMin) {
                $msgAviso = "⚠️ Preço original R$ " . number_format($precoOrig,2,',','.') .
                            " abaixo do mínimo R$ " . number_format($precoMin,2,',','.') .
                            ". Valor ajustado.";
                $precoAplicar = $precoMin;
            } else {
                $precoAplicar = $precoOrig;
            }
            $precoAplicar = round($precoAplicar * $fator, 2);
        }

        $precoAplicarJs = number_format($precoAplicar, 2, '.', '');
        $fatorJs = number_format($fator, 4, '.', '');
    ?>
<tr class="produto-linha"
    data-cod="<?= htmlspecialchars($row['CodProd']) ?>"
    data-desc="<?= htmlspecialchars($row['DescProd'], ENT_QUOTES) ?>"
    data-preco="<?= $precoAplicarJs ?>"
    data-fator="<?= $fatorJs ?>"
    data-msg="<?= htmlspecialchars($msgAviso, ENT_QUOTES) ?>">
  <td><?= htmlspecialchars($row['CodProd']) ?></td>
  <td><?= htmlspecialchars($row['DescProd']) ?></td>
  <td class="num"><b><?= number_format($precoAplicar,2,',','.') ?></b></td>
  <td class="num"><?= is_null($precoOrig) ? '-' : number_format($precoOrig,2,',','.') ?></td>
  <td class="num"><?= $precoMin > 0 ? number_format($precoMin,2,',','.') : '-' ?></td>
  <td class="num"><?= $dataVal ? htmlspecialchars($dataVal) : '-' ?></td>
</tr>
<?php endwhile; ?>
</tbody>
</table>

<?php if ($debug): ?>
  <div class="debug" style="margin-top:8px;">
    <strong>DEBUG:</strong> CodMerc=<?=htmlspecialchars($codMerc, ENT_QUOTES)?> — (mostrando preço mais recente válido por produto)
  </div>
<?php endif; } ?>

<div id="msgAviso"></div>

<script>
document.addEventListener('DOMContentLoaded', () => {
  const linhas = document.querySelectorAll('.produto-linha');
  linhas.forEach(tr => {
    tr.addEventListener('click', () => selecionarLinha(tr));
    tr.addEventListener('keydown', e => {
      if (e.key === 'Enter') {
        e.preventDefault();
        selecionarLinha(tr);
      }
    });
    tr.tabIndex = 0;
  });

  document.addEventListener('keydown', e => {
    if (e.key === 'Escape') window.close();
  });
});

function selecionarLinha(tr) {
  const cod   = tr.dataset.cod;
  const desc  = tr.dataset.desc;
  const preco = tr.dataset.preco;
  const fator = tr.dataset.fator;
  const msg   = tr.dataset.msg;

  selecionar(cod, desc, preco, fator);

  if (msg && msg.trim() !== '') mostrarAviso(msg);

  setTimeout(() => window.close(), 0);
}

function selecionar(cod, desc, preco, fator) {
  if (!window.opener || window.opener.closed) return;
  try {
    const w = window.opener;
    const codEl = w.document.getElementById('codprod');
    const descEl = w.document.getElementById('descricaoLabel');
    const precoEl = w.document.getElementById('preco');

    if (codEl) codEl.value = cod;
    if (descEl) descEl.innerText = desc;

    if (preco && parseFloat(preco) > 0) {
      precoEl.value = parseFloat(preco).toFixed(2);
      const fatorEl = w.document.getElementById('FatorPreco_hidden');
      if (fatorEl) fatorEl.value = fator;
      if (typeof w.calcTotalLinha === 'function') w.calcTotalLinha();
    }

    const qty = w.document.getElementById('qty');
    if (qty) { qty.focus(); qty.select(); }
  } catch (e) {
    console.error('Erro ao retornar produto do popup:', e);
  }
}

function mostrarAviso(msg) {
  const aviso = document.getElementById('msgAviso');
  aviso.innerHTML = msg;
  aviso.style.display = 'block';
  setTimeout(() => aviso.style.display = 'none', 4000);
}
</script>
</body>
</html>
