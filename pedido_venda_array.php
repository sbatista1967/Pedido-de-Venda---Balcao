<?php
session_start();

/**
 * ============================================================
 *  pedido_venda_array.php — versão com Mercado-Padrão + vendedor automático
 *  Corrigido para PHP 8.2+ (bind_param com variáveis)
 * ============================================================
 */

/* ====== CONFIG DB ====== */
$dbHost = '127.0.0.1';
$dbUser = 'root';
$dbPass = 'Neologica@100';
$dbName = 'neocom3';
$conn = new mysqli($dbHost, $dbUser, $dbPass, $dbName);
if ($conn->connect_error) die("Erro conexão: " . $conn->connect_error);
$conn->set_charset('utf8');

/* ====== EMPRESA FIXA ====== */
define('CODEMP_FIXO', '138');
$_SESSION['usuario'] = 'ADMIN';

/* ============================================================
   VENDEDOR AUTOMÁTICO (fixo ou combo)
   ============================================================ */
$sessionUser   = $_SESSION['usuario'] ?? '';
$userCodVend   = '';
$userVendNome  = '';
$vendedor_fixo = false;
$vendedores    = [];


if ($sessionUser !== '') {
    // 🔹 Consulta otimizada: une z_usuario + vendrep para pegar nome e código
    $sql = "
        SELECT 
            TRIM(COALESCE(u.CodVend, '')) AS CodVend,
            TRIM(COALESCE(v.RazSoc, '')) AS RazSoc
        FROM z_usuario u
        LEFT JOIN vendrep v ON v.CodVend = u.CodVend
        WHERE LOWER(TRIM(u.Usuario)) = LOWER(TRIM(?))
        LIMIT 1
    ";

    $stmt = $conn->prepare($sql);
    if ($stmt) {
        $stmt->bind_param("s", $sessionUser);
        $stmt->execute();
        $rs = $stmt->get_result();
        if ($rs && $rs->num_rows > 0) {
            $r = $rs->fetch_assoc();
            if (!empty($r['CodVend'])) {
                $userCodVend   = trim($r['CodVend']);
                $userVendNome  = trim($r['RazSoc']);
                $vendedor_fixo = true;
            }
        }
        $stmt->close();
    } else {
        error_log("Erro ao preparar SELECT vendedor automático: " . $conn->error);
    }
}

// 🔸 Se não for vendedor fixo, carrega lista completa da tabela vendrep
if (!$vendedor_fixo) {
    $sql = "SELECT TRIM(CodVend) AS CodVend, TRIM(RazSoc) AS RazSoc
              FROM vendrep
             ORDER BY RazSoc";
    $res = $conn->query($sql);
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $vendedores[] = [
                'CodVend' => $row['CodVend'],
                'RazSoc'  => $row['RazSoc']
            ];
        }
    }
}

// OPCIONAL: log para depuração (pode comentar)
# echo "<!-- vendedor_fixo=" . ($vendedor_fixo?1:0) . " CodVend=$userCodVend Nome=$userVendNome -->";


/* ====== MERCADO PADRÃO (parametro.partexto) ====== */
$mercadoPadrao = '';
$mercado_fixo  = false;   // ✅ evita o aviso "undefined variable"

$codEmpVar = CODEMP_FIXO;
$stmt = $conn->prepare("SELECT partexto FROM parametro WHERE codemp = ? AND parametro = 'MERCADO-PADRÃO' LIMIT 1");
if ($stmt) {
    $stmt->bind_param("s", $codEmpVar);
    $stmt->execute();
    $rs = $stmt->get_result();
    if ($rs && $rs->num_rows) {
        $r = $rs->fetch_assoc();
        if (!empty(trim((string)$r['partexto']))) {
            $mercadoPadrao = trim((string)$r['partexto']); // só preenche default
        }
    }
    $stmt->close();
}

/* Carrega rótulo (cod - desc) do mercado padrão */
if ($mercado_fixo) {
    $stmt2 = $conn->prepare("SELECT CONCAT(CodMerc,' - ',DescMerc) AS rotulo FROM mercado WHERE CodMerc = ? LIMIT 1");
    if ($stmt2) {
        $stmt2->bind_param("s", $mercadoPadrao);
        $stmt2->execute();
        $rs2 = $stmt2->get_result();
        if ($rs2 && $rs2->num_rows) {
            $r2 = $rs2->fetch_assoc();
            $mercadoPadraoRotulo = $r2['rotulo'];
        } else {
            $mercadoPadraoRotulo = $mercadoPadrao; // fallback
        }
        $stmt2->close();
    }
}




/* ====== ESTADO EM SESSÃO ====== */
if (!isset($_SESSION['pedido'])) $_SESSION['pedido'] = ['detalhes' => []];
$pedido =& $_SESSION['pedido'];

/* ====== FUNÇÕES AUX ====== */
function calc_item_total($q,$p,$d){ return round(($p-$d)*$q,2); }
function calc_total(&$itens){
    $t=0;
    foreach($itens as &$i){
        $i['total'] = calc_item_total((float)$i['qty'], (float)$i['preco'], (float)$i['desc']);
        $t += $i['total'];
    }
    return $t;
}
function as_null($v){ return ($v===null || $v==='') ? null : $v; }

/** Gera número de pedido a partir de empresa.UltPedido; se já existir, usa MAX+1 */
function geraNumeroPedido(mysqli $conn, string $codEmp): int {
    // $codEmp é parâmetro (variável local) — ok para bind_param
    $stmt = $conn->prepare("SELECT UltPedido FROM empresa WHERE CodEmp = ?");
    if (!$stmt) throw new Exception("Erro preparar geraNumeroPedido (empresa)");
    $stmt->bind_param("s", $codEmp);
    $stmt->execute();
    $rs = $stmt->get_result();
    if (!$rs || !$rs->num_rows) throw new Exception("Empresa não encontrada: $codEmp");
    $ult = (int)$rs->fetch_assoc()['UltPedido'];
    $novo = $ult + 1;

    $stmt = $conn->prepare("SELECT 1 FROM pedido WHERE CodEmp=? AND NumPedido=? LIMIT 1");
    if (!$stmt) throw new Exception("Erro preparar geraNumeroPedido (pedido)");
    $stmt->bind_param("si", $codEmp, $novo);
    $stmt->execute();
    $existe = $stmt->get_result()->num_rows > 0;

    if ($existe) {
        $stmt = $conn->prepare("SELECT IFNULL(MAX(NumPedido),0) AS maxPed FROM pedido WHERE CodEmp=?");
        if (!$stmt) throw new Exception("Erro preparar geraNumeroPedido (max)");
        $stmt->bind_param("s", $codEmp);
        $stmt->execute();
        $r = $stmt->get_result()->fetch_assoc();
        $novo = (int)$r['maxPed'] + 1;
    }
    return $novo;
}

/** Carrega cabeçalho do pedido */
function carregarCabecalho(mysqli $conn, string $codEmp, int $num){
    $sql = "SELECT p.CodEmp, p.NumPedido, p.SitPedido, p.CodPessoa, p.TipoPedido, 
                   p.CodNatureza, p.CodVend,
                   TRIM(v.RazSoc) AS RazSocVend,
                   DATE_FORMAT(p.DtPedido,'%Y-%m-%d') as DtPedido,
                   p.CodMerc,
                   TRIM(m.DescMerc) AS DescMerc,
                   p.CodCond, p.TipoTitulo, p.CodBanco
            FROM pedido p
            LEFT JOIN vendrep v ON v.CodVend = p.CodVend
            LEFT JOIN mercado m ON m.CodMerc = p.CodMerc
            WHERE p.CodEmp=? AND p.NumPedido=?";
    $stmt = $conn->prepare($sql);
    if (!$stmt) return null;
    $stmt->bind_param("si", $codEmp, $num);
    $stmt->execute();
    $rs = $stmt->get_result();
    return $rs && $rs->num_rows ? $rs->fetch_assoc() : null;
}


/** Busca Razão Social do cliente para exibir */
function nomePessoa(mysqli $conn, $codPessoa){
    if(!$codPessoa) return '';
    $stmt = $conn->prepare("SELECT RazSoc FROM pessoa WHERE CodPessoa=?");
    if (!$stmt) return '';
    $stmt->bind_param("s", $codPessoa);
    $stmt->execute();
    $rs = $stmt->get_result();
    if($rs && $rs->num_rows){ $r=$rs->fetch_assoc(); return $r['RazSoc']; }
    return '';
}

/** Carrega itens do pedido (peditem) para a UI */
function carregarItens(mysqli $conn, string $codEmp, int $num){
    $sql = "SELECT Item, CodProd, DescrLonga, Quantidade, VlUnit, Desconto, VlTotItem
            FROM peditem
            WHERE CodEmp=? AND NumPedido=?
            ORDER BY Item";
    $stmt = $conn->prepare($sql);
    if (!$stmt) return [];
    $stmt->bind_param("si", $codEmp, $num);
    $stmt->execute();
    $rs = $stmt->get_result();
    $itens = [];
    while($r=$rs->fetch_assoc()){
        $itens[] = [
            'id'       => uniqid(),
            'item'     => (int)$r['Item'],
            'codprod'  => (string)$r['CodProd'],
            'descricao'=> (string)$r['DescrLonga'],
            'qty'      => (float)$r['Quantidade'],
            'preco'    => (float)$r['VlUnit'],
            'desc'     => (float)$r['Desconto'],
            'total'    => (float)$r['VlTotItem'],
        ];
    }
    return $itens;
}

/** Salva cabeçalho+itens; delete+insert itens; atualiza UltPedido quando novo */
function salvarPedidoCompleto(mysqli $conn, array $cab, array $itens){
    $codEmp    = CODEMP_FIXO;
    $num       = isset($cab['NumPedido']) && $cab['NumPedido'] !== '' ? (int)$cab['NumPedido'] : null;
    $sit       = $cab['SitPedido']   ?? 'A';
    $codPessoa = as_null($cab['CodPessoa'] ?? null);
    $tipo      = $cab['TipoPedido']  ?? 'V';
    $natureza  = as_null($cab['CodNatureza'] ?? null);
    $vend      = as_null($cab['CodVend'] ?? null);

    // Datas (espera ISO yyyy-mm-dd)
    $dtPed     = ($cab['DtPedido'] ?? '') === '' ? date('Y-m-d') : $cab['DtPedido'];

    $codMerc   = as_null($cab['CodMerc'] ?? null);
    $codCond   = as_null($cab['CodCond'] ?? null);
    $tipoTit   = as_null($cab['TipoTitulo'] ?? null);
    $codBanco  = as_null($cab['CodBanco'] ?? null);

    $conn->begin_transaction();
    try{
        if (!$num){
            $num = geraNumeroPedido($conn, $codEmp);
        }

        // Verifica se cabeçalho existe
        $stmt = $conn->prepare("SELECT 1 FROM pedido WHERE CodEmp=? AND NumPedido=?");
        if (!$stmt) throw new Exception("Erro preparar select em salvarPedidoCompleto");
        $stmt->bind_param("si", $codEmp, $num);
        $stmt->execute();
        $existe = $stmt->get_result()->num_rows > 0;
        $stmt->close();

        if ($existe){
            $sql = "UPDATE pedido SET SitPedido=?, CodPessoa=?, TipoPedido=?, CodNatureza=?, CodVend=?,
                    DtPedido=?, CodMerc=?, CodCond=?, TipoTitulo=?, CodBanco=?,
                    DtUltAlt=CURDATE(), HrUltAlt=CURTIME()
                    WHERE CodEmp=? AND NumPedido=?";
            $stmt = $conn->prepare($sql);
            if(!$stmt) throw new Exception("Erro preparar update cabeçalho: ".$conn->error);
            $u_sit     = $sit;
            $u_codPessoa = $codPessoa;
            $u_tipo    = $tipo;
            $u_natureza= $natureza;
            $u_vend    = $vend;
            $u_dtPed   = $dtPed;
            $u_codMerc = $codMerc;
            $u_codCond = $codCond;
            $u_tipoTit = $tipoTit;
            $u_codBanco= $codBanco;
            $u_codEmp  = $codEmp;
            $u_num     = $num;
            $stmt->bind_param(
                "sssssssssssi",
                $u_sit, $u_codPessoa, $u_tipo, $u_natureza, $u_vend,
                $u_dtPed, $u_codMerc, $u_codCond, $u_tipoTit, $u_codBanco,
                $u_codEmp, $u_num
            );
            if(!$stmt->execute()) throw new Exception("Erro salvar cabeçalho (update): ".$stmt->error);
            $stmt->close();
        } else {
            $sql = "INSERT INTO pedido
                   (CodEmp, NumPedido, SitPedido, CodPessoa, TipoPedido, CodNatureza, CodVend,
                    DtPedido, CodMerc, CodCond, TipoTitulo, CodBanco,
                    DtUltAlt, HrUltAlt)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURDATE(), CURTIME())";
            $stmt = $conn->prepare($sql);
            if(!$stmt) throw new Exception("Erro preparar insert cabeçalho: ".$conn->error);

            $i_codEmp   = $codEmp;
            $i_num      = $num;
            $i_sit      = $sit;
            $i_codPessoa= $codPessoa;
            $i_tipo     = $tipo;
            $i_natureza = $natureza;
            $i_vend     = $vend;
            $i_dtPed    = $dtPed;
            $i_codMerc  = $codMerc;
            $i_codCond  = $codCond;
            $i_tipoTit  = $tipoTit;
            $i_codBanco = $codBanco;

            $stmt->bind_param(
                "sissssssssss",
                $i_codEmp, $i_num, $i_sit, $i_codPessoa, $i_tipo, $i_natureza, $i_vend,
                $i_dtPed, $i_codMerc, $i_codCond, $i_tipoTit, $i_codBanco
            );
            if(!$stmt->execute()) throw new Exception("Erro salvar cabeçalho (insert): ".$stmt->error);
            $stmt->close();

            // Atualiza UltPedido na tabela empresa
            $upd = $conn->prepare("UPDATE empresa SET UltPedido=? WHERE CodEmp=?");
            if(!$upd) throw new Exception("Erro preparar update empresa.UltPedido: ".$conn->error);
            $upd->bind_param("is", $num, $codEmp);
            if(!$upd->execute()) throw new Exception("Erro atualizar empresa.UltPedido: ".$upd->error);
            $upd->close();
        }

        // Limpa itens e reinsere
        $stmt = $conn->prepare("DELETE FROM peditem WHERE CodEmp=? AND NumPedido=?");
        if(!$stmt) throw new Exception("Erro preparar delete itens: ".$conn->error);
        $stmt->bind_param("si", $codEmp, $num);
        if(!$stmt->execute()) throw new Exception("Erro limpar itens: ".$stmt->error);
        $stmt->close();

        $itemSeq = 0;
        $ins = $conn->prepare("INSERT INTO peditem
             (CodEmp, NumPedido, Item, CodProd, DescrLonga, Quantidade, VlUnit, Desconto, VlTotItem, DtUltAlt, HrUltAlt)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, CURDATE(), CURTIME())");
        if(!$ins) throw new Exception("Erro preparar insert peditem: ".$conn->error);

        foreach($itens as $e){
            $cod  = trim($e['codprod'] ?? '');
            $desc = trim($e['descricao'] ?? '');
            $qty  = (float)($e['qty'] ?? 0);
            $vl   = (float)($e['preco'] ?? 0);
            $des  = (float)($e['desc'] ?? 0);
            if(!$cod || $qty<=0) continue;

            $tot = calc_item_total($qty, $vl, $des);
            $itemSeq++;

            $b_codEmp  = $codEmp;
            $b_num     = $num;
            $b_itemSeq = $itemSeq;
            $b_cod     = $cod;
            $b_desc    = $desc;
            $b_qty     = $qty;
            $b_vl      = $vl;
            $b_des     = $des;
            $b_tot     = $tot;

            $ins->bind_param("siissdddd", $b_codEmp, $b_num, $b_itemSeq, $b_cod, $b_desc, $b_qty, $b_vl, $b_des, $b_tot);
            if(!$ins->execute()) throw new Exception("Erro inserir item {$itemSeq}: ".$ins->error);
        }
        $ins->close();

        $conn->commit();
        return $num;

    }catch(Exception $e){
        $conn->rollback();
        throw $e;
    }
}

/** Reordenar itens da sessão com base em lista de ids */
function reordenar_itens_sessao_por_ordem_ids(array $ordemIds){
    if (!isset($_SESSION['pedido']['detalhes'])) return;
    $orig = $_SESSION['pedido']['detalhes'];
    $map = [];
    foreach($orig as $it){ $map[$it['id']] = $it; }
    $novo = [];
    foreach($ordemIds as $id){
        if(isset($map[$id])) $novo[] = $map[$id];
    }
    foreach($orig as $it){
        if(!in_array($it['id'], $ordemIds, true)) $novo[] = $it;
    }
    $_SESSION['pedido']['detalhes'] = $novo;
}

/* ====== Carrega MERCADOS para o combo (server-side) ====== */
$mercados = [];
$qr = $conn->query("SELECT CodMerc, CONCAT(CodMerc,' - ',DescMerc) AS rotulo FROM mercado ORDER BY CodMerc");
if ($qr) {
    while ($r = $qr->fetch_assoc()) {
        $mercados[] = ['CodMerc' => $r['CodMerc'], 'rotulo' => $r['rotulo']];
    }
}


/* ====== Carrega COND.PAGAMENTO para o combo (server-side) ====== */
$condpagamento = [];
$qr = $conn->query("SELECT CodCond, CONCAT(CodCond,' - ',DescCond) AS rotulo FROM CondPagto ORDER BY CodCond");
if($qr){
    while($r=$qr->fetch_assoc()){
        $condpagamento[] = ['CodCond'=>$r['CodCond'], 'rotulo'=>$r['rotulo']];
    }
}

/* ====== Carrega TIPO TITULO para o combo (server-side) ====== */
$titulo = [];
$qr = $conn->query("SELECT TipoTitulo, CONCAT(TipoTitulo,' - ',DescTipoTitulo) AS rotulo FROM TipoTitulo ORDER BY DescTipoTitulo");
if($qr){
    while($r=$qr->fetch_assoc()){
        $titulo[] = ['TipoTitulo'=>$r['TipoTitulo'], 'rotulo'=>$r['rotulo']];
    }
}

/* ====== Carrega PORTADOR (Banco) para o combo (server-side) ====== */
$portador = [];
$qr = $conn->query("SELECT CodBanco, CONCAT(CodBanco,' - ',COALESCE(DescBanco,'')) AS rotulo FROM Banco ORDER BY CodBanco, DescBanco");
if($qr){
    while($r=$qr->fetch_assoc()){
        $portador[] = ['CodBanco'=>$r['CodBanco'], 'rotulo'=>$r['rotulo']];
    }
}


/* Se não houver vendedor fixo, carrega lista da tabela vendrep */
if (!$vendedor_fixo) {
    $sqlVend = "SELECT CodVend, RazSoc FROM vendrep ORDER BY RazSoc";
    $resVend = $conn->query($sqlVend);
    if ($resVend && $resVend->num_rows > 0) {
        while ($r = $resVend->fetch_assoc()) {
            $vendedores[] = [
                'CodVend' => trim($r['CodVend']),
                'RazSoc'  => trim($r['RazSoc'])
            ];
        }
    } else {
        error_log("⚠️ Nenhum vendedor retornado da vendrep ou erro SQL: ".$conn->error);
    }
}


/* ====== ROTEADOR AJAX ====== */
if(isset($_GET['action'])){
    $a=$_GET['action'];


// Verifica produto exato + busca preço pelo Mercado (CodMerc)
if($a === 'verifica_produto'){
    $codProd = trim($_GET['cod'] ?? '');
    $codMerc = trim($_GET['mercado'] ?? '');
    $precoFinal = 0.0;
    $precoMin = 0.0;
    $descProd = '';

    if ($codProd === '') {
        echo json_encode(['status'=>'erro','msg'=>'Código de produto vazio']); exit;
    }

    // 1️⃣ Busca produto
    $stmt = $conn->prepare("SELECT CodProd, DescProd FROM produto WHERE CodProd = ?");
    if (!$stmt) {
        echo json_encode(['status'=>'erro','msg'=>'Erro preparar produto']); exit;
    }
    $stmt->bind_param("s", $codProd);
    $stmt->execute();
    $rs = $stmt->get_result();
    if (!$rs || !$rs->num_rows) {
        echo json_encode(['status'=>'erro','msg'=>'Produto não encontrado']); exit;
    }
    $row = $rs->fetch_assoc();
    $descProd = trim($row['DescProd'] ?? '');
    $stmt->close();

    // 2️⃣ Se informado o mercado, tenta obter o preço da lista
    if ($codMerc !== '') {
        $sqlMerc = "SELECT CodLista, FatorPreco FROM mercado WHERE CodMerc = ?";
        $stmt2 = $conn->prepare($sqlMerc);
        if ($stmt2) {
            $stmt2->bind_param("s", $codMerc);
            $stmt2->execute();
            $rs2 = $stmt2->get_result();
            if ($rs2 && $rs2->num_rows > 0) {
                $merc = $rs2->fetch_assoc();
                $codLista = trim($merc['CodLista'] ?? '');
                $fator = (float)($merc['FatorPreco'] ?? 1.0);

                if ($codLista !== '') {
                    $sqlPreco = "
                        SELECT Preco, PrecoMin, DataValidade
                        FROM precos
                        WHERE CodLista = ? AND CodProd = ?
                        ORDER BY DataValidade DESC
                        LIMIT 1
                    ";
                    $stmt3 = $conn->prepare($sqlPreco);
                    if ($stmt3) {
                        $stmt3->bind_param("ss", $codLista, $codProd);
                        $stmt3->execute();
                        $rs3 = $stmt3->get_result();
                        if ($rs3 && $rs3->num_rows > 0) {
                            $p = $rs3->fetch_assoc();
                            $valido = true;
                            if (!empty($p['DataValidade'])) {
                                $valido = (strtotime($p['DataValidade']) >= strtotime(date('Y-m-d')));
                            }
                            if ($valido) {
                                $preco = (float)$p['Preco'];
                                $precoMin = (float)$p['PrecoMin'];

                                // Aplica fator
                                $fatorUsado = ($fator ?: 1.0);
                                $precoFinal = $preco * $fatorUsado;
                                $precoMinFinal = $precoMin > 0 ? $precoMin * $fatorUsado : 0;

                                // Retorna ambos os preços e se há mínimo
                                echo json_encode([
                                    'status'      => 'ok',
                                    'codprod'     => $codProd,
                                    'descprod'    => $descProd,
                                    'preco'       => round($precoFinal, 2),
                                    'precomin'    => round($precoMinFinal, 2)
                                ]);
                                exit;
                            }

                        }
                        $stmt3->close();
                    }
                }
            }
            $stmt2->close();
        }
    }

    echo json_encode([
        'status'   => 'ok',
        'codprod'  => $codProd,
        'descprod' => $descProd,
        'preco'    => round($precoFinal, 2)
    ]);
    exit;
}



    // Verifica pessoa por código exato — retorna também CodMerc e CodVend (se houver)
if($a==='verifica_pessoa'){
    $cod = trim($_GET['cod'] ?? '');

    // 🔍 DEBUG TEMPORÁRIO
    error_log("=== DEBUG verifica_pessoa ===");
    error_log("Recebido cod=" . $cod);

    if ($cod === '') { echo json_encode(['status'=>'erro','msg'=>'Código vazio']); exit; }

    $sql = "
        SELECT CodPessoa, RazSoc, CodMerc, CodVend
        FROM pessoa
        WHERE TRIM(UPPER(CodPessoa)) = TRIM(UPPER(?))
        LIMIT 1
    ";

    if ($stmt = $conn->prepare($sql)) {
        $stmt->bind_param("s", $cod);
        $stmt->execute();
        $rs = $stmt->get_result();

        // 🔍 Loga o número de linhas retornadas
        if ($rs) {
            error_log("Linhas encontradas: " . $rs->num_rows);
        } else {
            error_log("ResultSet nulo. Erro: ".$conn->error);
        }

        if ($rs && $rs->num_rows > 0) {
            $r = $rs->fetch_assoc();
            error_log("Cliente encontrado: " . print_r($r, true));

            echo json_encode([
                'status'    => 'ok',
                'CodPessoa' => $r['CodPessoa'],
                'RazSoc'    => $r['RazSoc'] ?? '',
                'CodMerc'   => $r['CodMerc'] ?? '',
                'CodVend'   => $r['CodVend'] ?? ''
            ]);
            exit;
        } else {
            echo json_encode(['status'=>'erro','msg'=>'Cliente não encontrado']);
            exit;
        }
    } else {
        error_log("Erro preparar SQL: " . $conn->error);
        echo json_encode(['status'=>'erro','msg'=>'Erro preparar SQL']);
        exit;
    }
}


// === ATUALIZAR/REFRESH DO VENDEDOR (reconsulta z_usuario / vendeRep) ===
if ($a === 'refresh_vendedor') {
    $sessionUser = $_SESSION['usuario'] ?? '';
    $codEmpVar = CODEMP_FIXO;

    if ($sessionUser === '') {
        echo json_encode(['status'=>'ok','vendedor_fixo'=>false,'vendedores'=>[]]);
        exit;
    }

    // Tenta buscar CodVend vinculado ao usuário (com JOIN para obter nome direto)
    $sqlUser = "
        SELECT TRIM(COALESCE(u.CodVend,'')) AS CodVend,
               TRIM(COALESCE(v.RazSoc,'')) AS RazSoc
        FROM z_usuario u
        LEFT JOIN vendrep v ON v.CodVend = u.CodVend
        WHERE (u.Usuario = ? OR u.usuario = ?) AND (u.CodEmp = ? OR u.codemp = ?)
        LIMIT 1
    ";
    if ($stmt = $conn->prepare($sqlUser)) {
        $stmt->bind_param("ssss", $sessionUser, $sessionUser, $codEmpVar, $codEmpVar);
        $stmt->execute();
        $rs = $stmt->get_result();
        if ($rs && $rs->num_rows > 0) {
            $r = $rs->fetch_assoc();
            $codvend = trim($r['CodVend'] ?? '');
            $razsoc  = trim($r['RazSoc'] ?? '');
            if ($codvend !== '') {
                echo json_encode([
                    'status' => 'ok',
                    'vendedor_fixo' => true,
                    'CodVend' => $codvend,
                    'RazSoc'  => $razsoc
                ]);
                $stmt->close();
                exit;
            }
        }
        $stmt->close();
    } else {
        // em caso de erro, continua e retorna lista (não quebra a tela)
        error_log("Erro preparar refresh_vendedor: " . $conn->error);
    }

    // Se não há vendedor fixo, retorna lista de venderes para popular o select
    $vendedores = [];
    $sql = "SELECT TRIM(CodVend) AS CodVend, TRIM(RazSoc) AS RazSoc FROM vendrep ORDER BY RazSoc";
    $res = $conn->query($sql);
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $vendedores[] = ['CodVend' => $r['CodVend'], 'RazSoc' => $r['RazSoc']];
        }
    }

    echo json_encode([
        'status' => 'ok',
        'vendedor_fixo' => false,
        'vendedores' => $vendedores
    ]);
    exit;
}

    // Adiciona item (sessão)
    if($a==='add_item_ajax'){
        $cod = $_POST['codprod'] ?? '';
        $desc= $_POST['descricao'] ?? '';
        $q   = (float)($_POST['qty'] ?? 0);
        $p   = (float)($_POST['preco'] ?? 0);
        $d   = (float)($_POST['desc_vl'] ?? 0);
        if($cod && $desc && $q>0){
            $pedido['detalhes'][]=[
                'id'=>uniqid(),
                'codprod'=>$cod,
                'descricao'=>$desc,
                'qty'=>$q,
                'preco'=>$p,
                'desc'=>$d,
                'total'=>calc_item_total($q,$p,$d)
            ];
        }
        $tg=calc_total($pedido['detalhes']);
        echo json_encode(['status'=>'ok','itens'=>$pedido['detalhes'],'totalGeral'=>number_format($tg,2,',','.')]); exit;
    }

    // Edita item (sessão)
    if($a==='edit_item_ajax'){
        $id=$_POST['id'] ?? '';
        $q =(float)($_POST['qty'] ?? 0);
        $p =(float)($_POST['preco'] ?? 0);
        $d =(float)($_POST['desc_vl'] ?? 0);
        foreach($pedido['detalhes'] as &$i){
            if(($i['id']??'')===$id){
                $i['qty']=$q; $i['preco']=$p; $i['desc']=$d; $i['total']=calc_item_total($q,$p,$d);
            }
        }
        $tg=calc_total($pedido['detalhes']);
        echo json_encode(['status'=>'ok','itens'=>$pedido['detalhes'],'totalGeral'=>number_format($tg,2,',','.')]); exit;
    }

    // Remove item (sessão)
    if($a==='remove_item_ajax'){
        if(isset($_POST['id'])){
            $id=$_POST['id'];
            $pedido['detalhes']=array_values(array_filter($pedido['detalhes'],fn($i)=>$i['id']!=$id));
        }else{
            $pedido['detalhes']=[];
        }
        $tg=calc_total($pedido['detalhes']);
        echo json_encode(['status'=>'ok','itens'=>$pedido['detalhes'],'totalGeral'=>number_format($tg,2,',','.')]); exit;
    }

    // Gera número (não salva)
    if($a==='gera_numero_pedido'){
        try{
            $num = geraNumeroPedido($conn, CODEMP_FIXO);
            echo json_encode(['status'=>'ok','numero'=>$num]); exit;
        }catch(Exception $e){
            echo json_encode(['status'=>'erro','msg'=>$e->getMessage()]); exit;
        }
    }

    // === EXCLUIR PEDIDO ===
    if ($a === 'excluir_pedido') {
        $num = (int)($_GET['numpedido'] ?? 0);
        if (!$num) { echo json_encode(['status'=>'erro','msg'=>'Número inválido']); exit; }

        $cab = carregarCabecalho($conn, CODEMP_FIXO, $num);
        if (!$cab) { echo json_encode(['status'=>'erro','msg'=>'Pedido não encontrado']); exit; }
        if (($cab['SitPedido'] ?? '') !== 'A') {
            echo json_encode(['status'=>'erro','msg'=>'Somente pedidos Em Aberto podem ser excluídos']); exit;
        }

        try {
            $conn->begin_transaction();

            // usa variáveis no bind_param
            $codEmpVar = CODEMP_FIXO;

            $stmt = $conn->prepare("DELETE FROM peditem WHERE CodEmp=? AND NumPedido=?");
            if(!$stmt) throw new Exception("Erro preparar delete peditem: ".$conn->error);
            $stmt->bind_param("si", $codEmpVar, $num);
            if(!$stmt->execute()) throw new Exception("Erro ao deletar itens: ".$stmt->error);
            $stmt->close();

            $stmt = $conn->prepare("DELETE FROM pedido WHERE CodEmp=? AND NumPedido=?");
            if(!$stmt) throw new Exception("Erro preparar delete pedido: ".$conn->error);
            $stmt->bind_param("si", $codEmpVar, $num);
            if(!$stmt->execute()) throw new Exception("Erro ao deletar cabeçalho: ".$stmt->error);
            $stmt->close();

            $conn->commit();
            echo json_encode(['status'=>'ok']); exit;

        } catch (Exception $e) {
            $conn->rollback();
            echo json_encode(['status'=>'erro','msg'=>$e->getMessage()]); exit;
        }
    }

    // === CANCELAR PEDIDO ===
    if ($a === 'cancelar_pedido') {
        $num = (int)($_GET['numpedido'] ?? 0);
        if (!$num) {
            echo json_encode(['status'=>'erro','msg'=>'Número inválido']); exit;
        }

        $cab = carregarCabecalho($conn, CODEMP_FIXO, $num);
        if (!$cab) {
            echo json_encode(['status'=>'erro','msg'=>'Pedido não encontrado']); exit;
        }
        if (($cab['SitPedido'] ?? '') !== 'A') {
            echo json_encode(['status'=>'erro','msg'=>'Somente pedidos Em Aberto podem ser cancelados']); exit;
        }

        try {
            $codEmpVar = CODEMP_FIXO;
            $stmt = $conn->prepare("UPDATE pedido SET SitPedido='C', DtUltAlt=CURDATE(), HrUltAlt=CURTIME() WHERE CodEmp=? AND NumPedido=?");
            if(!$stmt) throw new Exception("Erro preparar update: ".$conn->error);
            $stmt->bind_param("si", $codEmpVar, $num);
            if(!$stmt->execute()) throw new Exception("Erro ao atualizar: ".$stmt->error);
            $stmt->close();

            echo json_encode(['status'=>'ok']); exit;
        } catch(Exception $e) {
            echo json_encode(['status'=>'erro','msg'=>$e->getMessage()]); exit;
        }
    }

// === CARREGAR TIPOS DE TÍTULO ===
if (($a ?? $_GET['action'] ?? '') === 'carregar_tipotitulo') {
    $rs = $conn->query("
        SELECT TipoTitulo, DescTipoTitulo
        FROM tipotitulo
        WHERE MostranoBalcao = 'S'
        ORDER BY DescTipoTitulo
    ");
    $dados = [];
    while ($r = $rs->fetch_assoc()) {
        $dados[] = $r;
    }
    echo json_encode(['status'=>'ok','tipos'=>$dados]);
    exit;
}

// === CARREGAR CONDIÇÃO DE PAGAMENTO ===
if (($a ?? $_GET['action'] ?? '') === 'carregar_condpagto') {
    $cod = $_GET['cod'] ?? '';
    if (!$cod) { echo json_encode(['status'=>'erro','msg'=>'Código não informado']); exit; }

    $rs = $conn->query("SELECT * FROM condpagto WHERE CodCond = '{$cod}'");
    $row = $rs->fetch_assoc();

    if (!$row) {
        echo json_encode(['status'=>'erro','msg'=>'Condição não encontrada']);
        exit;
    }

    $parcelas = [];
    for ($i = 1; $i <= 24; $i++) {
        $prazo = (int)$row["Prazo{$i}"];
        $perc  = (float)$row["Percentual{$i}"];
        if ($perc > 0) {
            $parcelas[] = ['prazo' => $prazo, 'percentual' => $perc];
        }
    }

    echo json_encode([
        'status' => 'ok',
        'descricao' => $row['DescCond'],
        'acrescimo' => (float)$row['Acrescimo'],
        'periodo' => strtoupper($row['Periodo'] ?? 'D'),
        'parcelas' => $parcelas
    ]);
    exit;
}


// === CARREGAR PARCELAS DO PEDIDO (pedido_parcela) ===
if (($a ?? $_GET['action'] ?? '') === 'carregar_pagamento') {
    $num = (int)($_GET['numpedido'] ?? 0);
    $codEmp = $_SESSION['CodEmp'] ?? '001';
    $dados = [];

    $rs = $conn->query("
        SELECT Parcela, Titulo, Sufixo, DtVenc, ValParc, TipoTitulo, Obs
        FROM pedido_parcela
        WHERE CodEmp = '{$codEmp}' AND NumPedido = {$num}
        ORDER BY Parcela
    ");

    while ($r = $rs->fetch_assoc()) {
        $dados[] = $r;
    }

    echo json_encode(['status'=>'ok','parcelas'=>$dados]);
    exit;
}


    // === NAVEGAR PEDIDO (Anterior / Próximo) ===
    if ($a === 'navegar_pedido') {
        $dir = ($_GET['dir'] ?? '');
        $num = (int)($_GET['num'] ?? 0);
        $codEmpVar = CODEMP_FIXO;

        try {
            // Se estamos em modo inclusão (num = 0) -> comportamento especial pedido:
            // Anterior  => primeiro registro
            // Proximo   => último registro
            if ($num === 0) {
                if ($dir === 'anterior') {
                    $sql = "SELECT NumPedido FROM pedido WHERE CodEmp=? ORDER BY NumPedido ASC LIMIT 1";
                } elseif ($dir === 'proximo') {
                    $sql = "SELECT NumPedido FROM pedido WHERE CodEmp=? ORDER BY NumPedido DESC LIMIT 1";
                } else {
                    echo json_encode(['status'=>'erro','msg'=>'Direção inválida']); exit;
                }
                $stmt = $conn->prepare($sql);
                if(!$stmt) throw new Exception("Erro preparar navegar_pedido: ".$conn->error);
                $stmt->bind_param("s", $codEmpVar);
                $stmt->execute();
                $rs = $stmt->get_result();
                if ($rs && $rs->num_rows>0){
                    $novo = (int)$rs->fetch_assoc()['NumPedido'];
                    echo json_encode(['status'=>'ok','num'=>$novo]); exit;
                } else {
                    echo json_encode(['status'=>'erro','msg'=>'Nenhum pedido encontrado']); exit;
                }
            }

            // Modo normal: procura anterior (<) ou próximo (>)
            if ($dir === 'anterior') {
                $cmp = '<';
                $ord = 'DESC';
            } elseif ($dir === 'proximo') {
                $cmp = '>';
                $ord = 'ASC';
            } else {
                echo json_encode(['status'=>'erro','msg'=>'Direção inválida']); exit;
            }

            $sql = "SELECT NumPedido FROM pedido WHERE CodEmp=? AND NumPedido $cmp ? ORDER BY NumPedido $ord LIMIT 1";
            $stmt = $conn->prepare($sql);
            if(!$stmt) throw new Exception("Erro preparar navegar_pedido (normal): ".$conn->error);
            $stmt->bind_param("si", $codEmpVar, $num);
            $stmt->execute();
            $rs = $stmt->get_result();

            if ($rs && $rs->num_rows>0){
                $novo = (int)$rs->fetch_assoc()['NumPedido'];
                echo json_encode(['status'=>'ok','num'=>$novo]); exit;
            } else {
                $msg = ($dir==='anterior') ? 'Não há pedido anterior' : 'Não há pedido seguinte';
                echo json_encode(['status'=>'erro','msg'=>$msg]); exit;
            }

        } catch(Exception $e){
            echo json_encode(['status'=>'erro','msg'=>$e->getMessage()]); exit;
        }
    }

    // Carrega pedido (substitui itens sessão)
    if($a==='carregar_pedido'){
        $num = (int)($_GET['numpedido'] ?? 0);
        if(!$num){ echo json_encode(['status'=>'erro','msg'=>'NumPedido inválido']); exit; }

        $cab = carregarCabecalho($conn, CODEMP_FIXO, $num);
        if(!$cab){ echo json_encode(['status'=>'nao_encontrado']); exit; }

        $it = carregarItens($conn, CODEMP_FIXO, $num);
        $_SESSION['pedido']['detalhes'] = $it;

        $tg = calc_total($_SESSION['pedido']['detalhes']);
        $nomeCli = nomePessoa($conn, $cab['CodPessoa'] ?? '');

        echo json_encode([
            'status'=>'ok',
            'cabecalho'=>$cab,
            'cliente_nome'=>$nomeCli,
            'itens'=>$it,
            'totalGeral'=>number_format($tg,2,',','.')
        ]); exit;
    }

// === Gera parcelas JSON (pré-visualização) ===
if ($a === 'gerar_parcelas_json') {
    header('Content-Type: application/json; charset=utf-8');
    $codCond = $_GET['codcond'] ?? '';
    $total = (float)($_GET['total'] ?? 0);
    $dtPedido = $_GET['dtpedido'] ?? date('Y-m-d');

    if (!$codCond) {
        echo json_encode(['status'=>'error','msg'=>'Condição não informada']); exit;
    }

    $cond = $conn->query("SELECT * FROM condpagto WHERE CodCond='{$codCond}'")->fetch_assoc();
    if (!$cond) {
        echo json_encode(['status'=>'error','msg'=>'Condição não encontrada']); exit;
    }

    $acresc = (float)$cond['Acrescimo'];
    $periodo = strtoupper($cond['Periodo'] ?? 'D');
    $totalComAcresc = round($total * (1 + $acresc / 100), 2);

    // converte data (br -> iso se necessário)
    if (preg_match('/^\d{2}\/\d{2}\/\d{4}$/', $dtPedido)) {
        $p = explode('/', $dtPedido);
        $dtPedido = "{$p[2]}-{$p[1]}-{$p[0]}";
    }
    $dataBase = new DateTime($dtPedido);
    $seq = 0;
    $parcelas = [];

    for ($i=1; $i<=24; $i++) {
        $perc = (float)$cond["Percentual{$i}"];
        if ($perc <= 0) continue;
        $prazo = (int)$cond["Prazo{$i}"];
        $valor = round($totalComAcresc * $perc / 100, 2);

        $venc = clone $dataBase;
        if ($periodo === 'M') $venc->modify("+{$prazo} month");
        else $venc->modify("+{$prazo} day");

        $suf = chr(65 + ($seq % 26));
        if ($seq >= 26) $suf .= floor(($seq - 26) / 26) + 1;
        $seq++;

        $parcelas[] = [
            'Parcela' => $i,
            'Titulo' => '',
            'Sufixo' => $suf,
            'DtVenc' => $venc->format('d/m/Y'),
            'ValParc' => number_format($valor, 2, ',', '.'),
            'TipoTitulo' => '',
            'Obs' => ''
        ];
    }

    echo json_encode(['status'=>'ok','parcelas'=>$parcelas]);
    exit;
}

// === Gera parcelas (pré-visualização) ===
if ($a === 'gerar_parcelas_json') {
  header('Content-Type: application/json; charset=utf-8');
  $codCond = $_GET['codcond'] ?? '';
  $total = (float)($_GET['total'] ?? 0);
  $dtPedido = $_GET['dtpedido'] ?? date('Y-m-d');

  if (!$codCond) {
    echo json_encode(['status'=>'error','msg'=>'Condição não informada']); exit;
  }

  $cond = $conn->query("SELECT * FROM condpagto WHERE CodCond='{$codCond}'")->fetch_assoc();
  if (!$cond) {
    echo json_encode(['status'=>'error','msg'=>'Condição não encontrada']); exit;
  }

  $acresc = (float)$cond['Acrescimo'];
  $periodo = strtoupper($cond['Periodo'] ?? 'D');
  $totalComAcresc = $total * (1 + $acresc / 100);
  if (preg_match('/^\d{2}\/\d{2}\/\d{4}$/', $dtPedido)) {
    $p = explode('/', $dtPedido);
    $dtPedido = "{$p[2]}-{$p[1]}-{$p[0]}";
  }

  $base = new DateTime($dtPedido);
  $seq = 0;
  $parcelas = [];

  for ($i=1; $i<=24; $i++) {
    $perc = (float)$cond["Percentual{$i}"];
    if ($perc <= 0) continue;

    $prazo = (int)$cond["Prazo{$i}"];
    $valor = round($totalComAcresc * $perc / 100, 2);

    $venc = clone $base;
    ($periodo === 'M') ? $venc->modify("+{$prazo} month") : $venc->modify("+{$prazo} day");

    $suf = chr(65 + ($seq % 26));
    if ($seq >= 26) $suf .= floor(($seq - 26) / 26) + 1;
    $seq++;

    $parcelas[] = [
      'Parcela' => $i,
      'Titulo' => '', // ainda sem número do pedido
      'Sufixo' => $suf,
      'DtVenc' => $venc->format('d/m/Y'),
      'ValParc' => number_format($valor, 2, ',', '.'),
      'TipoTitulo' => '',
      'Obs' => ''
    ];
  }

  echo json_encode(['status'=>'ok','parcelas'=>$parcelas]);
  exit;
}


    // Salvar pedido (valida CodMerc e itens)
    if($a==='salvar_pedido'){
        $cab = [
            'NumPedido'     => $_POST['NumPedido'] ?? '',
            'SitPedido'     => $_POST['SitPedido'] ?? 'A',
            'CodPessoa'     => $_POST['CodPessoa'] ?? '',
            'TipoPedido'    => 'V',
            'CodNatureza'   => '',
            'CodVend'       => $_POST['CodVend'] ?? '',
            'DtPedido'      => $_POST['DtPedido'] ?: date('Y-m-d'), // se vier vazio, usa hoje
            'CodMerc'       => $_POST['CodMerc'] ?? '',
            'CodCond'       => $_POST['CodCond'] ?? '',
            'TipoTitulo'    => $_POST['TipoTitulo'] ?? '',
            'CodBanco'      => $_POST['CodBanco'] ?? '',
        ];

        // Valida: cliente obrigatório
        if (trim($cab['CodPessoa']) === '') {
            echo json_encode(['status'=>'erro','msg'=>'Informe o cliente antes de salvar o pedido.']);
            exit;
        }

        // Valida: Condicao de Pagamento obrigatório
        if (trim($cab['CodCond']) === '') {
            echo json_encode(['status'=>'erro','msg'=>'Informe a Condição de Pagamento antes de salvar o pedido.']);
            exit;
        }

        // Valida: Tipo de Titulo obrigatório
        if (trim($cab['TipoTitulo']) === '') {
            echo json_encode(['status'=>'erro','msg'=>'Informe o Tipo de Titulo antes de salvar o pedido.']);
            exit;
        }

        // Valida: Portador obrigatório
        if (trim($cab['CodBanco']) === '') {
            echo json_encode(['status'=>'erro','msg'=>'Informe o Portador antes de salvar o pedido.']);
            exit;
        }

        // Se o usuário tem codvend fixo, força no cabeçalho
        if (!empty($userCodVend)) {
            $cab['CodVend'] = $userCodVend;
        }

        // Reordenação (se enviada)
        if (isset($_POST['ordem']) && $_POST['ordem']!=='') {
            $ordemIds = json_decode($_POST['ordem'], true);
            if (is_array($ordemIds)) reordenar_itens_sessao_por_ordem_ids($ordemIds);
        }

        // Valida: itens
        $itens = $_SESSION['pedido']['detalhes'] ?? [];
        if (count($itens) === 0) {
            echo json_encode(['status'=>'erro','msg'=>'Não é possível salvar: o pedido não possui itens.']); exit;
        }

        // Valida: CodMerc obrigatório
        if (trim($cab['CodMerc']) === '') {
            echo json_encode(['status'=>'erro','msg'=>'Selecione o Mercado antes de salvar.']); exit;
        }

        // Confere existência de mercados
        $temMercado = false;
        $qrChk = $conn->query("SELECT 1 FROM mercado LIMIT 1");
        if($qrChk && $qrChk->num_rows>0) $temMercado = true;
        if(!$temMercado){
            echo json_encode(['status'=>'erro','msg'=>'Nenhum Mercado cadastrado. Cadastre em \"mercado\" para poder salvar.']); exit;
        }

        try{
            $num = salvarPedidoCompleto($conn, $cab, $itens);

            // Recarrega itens do banco e devolve à sessão
            $itAtual = carregarItens($conn, CODEMP_FIXO, $num);
            $_SESSION['pedido']['detalhes'] = $itAtual;
 $tg = calc_total($_SESSION['pedido']['detalhes']);
$totalGeral = $tg; // 🔹 garante que variável exista

// Define se é pedido novo (sem número anterior)
$numPedidoNovo = empty($cab['NumPedido']) || $cab['NumPedido'] == 0;

// === Gera automaticamente as parcelas conforme condição de pagamento ===
if ($numPedidoNovo && !empty($cab['CodCond'])) {
    $codEmp  = $_SESSION['CodEmp'] ?? '001';
    $num     = (int)($num ?? 0);
    $codCond = $cab['CodCond'];

    $cond = $conn->query("SELECT * FROM condpagto WHERE CodCond='{$codCond}'")->fetch_assoc();
    if ($cond) {
        $acresc = (float)$cond['Acrescimo'];
        $periodo = strtoupper($cond['Periodo'] ?? 'D');
        $totalComAcresc = (float)$totalGeral * (1 + $acresc/100);
        $dataBase = new DateTime($cab['DtPedido'] ?? date('Y-m-d'));
        $seq = 0;
        $parcelas = [];

        for ($i=1; $i<=24; $i++) {
            $perc = (float)$cond["Percentual{$i}"];
            if ($perc <= 0) continue;

            $prazo = (int)$cond["Prazo{$i}"];
            $valor = round($totalComAcresc * $perc / 100, 2);

            $venc = clone $dataBase;
            $periodo === 'M' ? $venc->modify("+{$prazo} month") : $venc->modify("+{$prazo} day");

            // Sufixo A..Z, depois A1..Z9
            $suf = chr(65 + ($seq % 26));
            if ($seq >= 26) $suf .= floor(($seq - 26) / 26) + 1;
            $seq++;

            $parcelas[] = [
                'CodEmp'     => $codEmp,
                'NumPedido'  => $num,
                'Parcela'    => $i,
                'Titulo'     => (string)$num,
                'Sufixo'     => $suf,
                'DtVenc'     => $venc->format('Y-m-d'),
                'ValParc'    => $valor,
                'TipoTitulo' => '',
                'Adiantamento' => 'N',
                'Obs'        => ''
            ];
        }

        // Apaga e insere parcelas
        $conn->query("DELETE FROM pedido_parcela WHERE CodEmp='{$codEmp}' AND NumPedido={$num}");
        $ins = $conn->prepare("
            INSERT INTO pedido_parcela
            (CodEmp, NumPedido, Parcela, Titulo, Sufixo, DtVenc, ValParc, TipoTitulo, Adiantamento, Obs)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'N', ?)
        ");

        foreach ($parcelas as $p) {
            $ins->bind_param(
                "siisssdss",
                $p['CodEmp'], $p['NumPedido'], $p['Parcela'],
                $p['Titulo'], $p['Sufixo'], $p['DtVenc'],
                $p['ValParc'], $p['TipoTitulo'], $p['Obs']
            );
            $ins->execute();
        }
        $ins->close();
        error_log("✅ Parcelas automáticas geradas para pedido {$num}");

        // === Após gravar as parcelas, sempre retorna as parcelas reais do banco ===
$parcelasSalvas = [];
$resParc = $conn->query("
  SELECT Parcela, Titulo, Sufixo,
         DATE_FORMAT(DtVenc,'%d/%m/%Y') AS DtVenc,
         FORMAT(ValParc,2,'de_DE') AS ValParc,
         TipoTitulo, Obs
  FROM pedido_parcela
  WHERE CodEmp='{$codEmp}' AND NumPedido={$num}
  ORDER BY Parcela
");
if ($resParc) {
  while($r = $resParc->fetch_assoc()) $parcelasSalvas[] = $r;
}

echo json_encode([
  'status'     => 'ok',
  'NumPedido'  => $num,
  'itens'      => $itAtual,
  'totalGeral' => number_format($tg,2,',','.'),
  'parcelas'   => $parcelasSalvas  // 👈 parcelas reais (espelho banco)
]);
exit;

    }
}

echo json_encode([
    'status'=>'ok',
    'NumPedido'=>$num,
    'itens'=>$itAtual,
    'totalGeral'=>number_format($tg,2,',','.')
]);
exit;

// Busca as parcelas salvas (para atualizar na tela)
$parcelasSalvas = [];
$resParc = $conn->query("SELECT Parcela, Titulo, Sufixo, DATE_FORMAT(DtVenc, '%d/%m/%Y') AS DtVenc,
                                FORMAT(ValParc, 2, 'de_DE') AS ValParc,
                                TipoTitulo, Obs
                         FROM pedido_parcela
                         WHERE CodEmp='{$codEmp}' AND NumPedido={$num}
                         ORDER BY Parcela");
if ($resParc) {
    while ($row = $resParc->fetch_assoc()) {
        $parcelasSalvas[] = $row;
    }
}

echo json_encode([
    'status'      => 'ok',
    'NumPedido'   => $num,
    'itens'       => $itAtual,
    'totalGeral'  => number_format($tg,2,',','.'),
    'parcelas'    => $parcelasSalvas // 👈 retorna pro front
]);
exit;





            echo json_encode([
                'status'=>'ok',
                'NumPedido'=>$num,
                'itens'=>$itAtual,
                'totalGeral'=>number_format($tg,2,',','.')
            ]); exit;

        }catch(Exception $e){
            echo json_encode(['status'=>'erro','msg'=>$e->getMessage()]); exit;
        }
    }

    // Limpar itens (novo pedido)
    if($a==='limpar_itens'){
        $_SESSION['pedido']['detalhes'] = [];
        echo json_encode(['status'=>'ok']); exit;
    }

    exit;
}

/* ====== TOTAL INICIAL ====== */
$totalGeral = calc_total($pedido['detalhes']);
?>
<!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<title>Pedido de Vendas</title>
<meta name="viewport" content="width=device-width,initial-scale=1">

<style>

.linha-cliente {
  display: grid;
  grid-template-columns: 100px 30px 1fr; /* 🔹 Código (fixo) + botão (fixo) + Nome (flexível) */
  gap: 6px;
  align-items: center;
  width: 100%;
}

.linha-cliente input {
  height: 24px;
  font-size: 13px;
}

#CodPessoa {
  text-align: center;
  font-weight: bold;
}

#NomePessoa {
  width: 100%;
  font-size: 13px;
}

.linha-cliente button {
  height: 24px;
  background: #fcb040;
  border: 1px solid #c5860a;
  border-radius: 4px;
  color: #000;
  font-weight: bold;
  cursor: pointer;
  padding: 0;
  line-height: 1;
  transition: background 0.2s;
}

.linha-cliente button:hover {
  background: #ffcf70;
}


body {
  font-family: "Segoe UI", Arial, sans-serif;
  margin: 10px;
  background: #f6f8fb;
  color: #222;
}

.box {
  background: #fff;
  padding: 8px;
  border-radius: 8px;
  box-shadow: 0 1px 3px rgba(0,0,0,.1);
}

/* Cabeçalho compacto */
.header-grid {
  display: grid;
  grid-template-columns: repeat(12, 1fr);
  gap: 6px; /* espaçamento uniforme entre colunas */
}
/* === Ajuste dos campos === */
.f-row {
  display: contents; /* mantém a estrutura do grid principal */
}
/* Cada campo ocupa colunas específicas (mantendo padrão 12 colunas) */
.header-field.col-2 { grid-column: span 2; }
.header-field.col-3 { grid-column: span 3; }
.header-field.col-5 { grid-column: span 5; }

.header-field {
  display: flex;
  flex-direction: column;
}
.header-field label {
  font-size: 12px;
  color: #555;
  margin-bottom: 3px;
}

/* Campos */
input[type="text"], input[type="number"], select, textarea {
  border: 1px solid #ccc;
  border-radius: 4px;
  padding: 3px 5px;
  height: 22px;
  box-sizing: border-box;
  width: 100%;
  font-size: 13px;
}
input.readonly, .readonly { background: #f7f7f7; }

button {
  cursor: pointer;
  font-size: 13px;
}

.btn {
  border: none;
  border-radius: 6px;
  padding: 5px 9px;
  font-size: 13px;
}
.btn-save { background: #198754; color: #fff; }
.btn-clear { background: #6c757d; color: #fff; }
.btn-warning { background: #ffc107; color: #000; }

.btn-icon {
  border: none;
  background: transparent;
  cursor: pointer;
  font-size: 14px;
  padding: 1px 3px;
}
.btn-success { color: #198754; }
.btn-danger { color: #dc3545; }
.btn-primary { color: #0d6efd; }

/* ==========================================================
   PADRONIZAÇÃO GLOBAL DOS CAMPOS DE CÓDIGO + BOTÃO (...)
   ========================================================== */

/* Container genérico dos campos de código (Pedido, Cliente, Produto, etc.) */
.codigo-container {
  display: flex;
  align-items: stretch;
  gap: 4px;
  width: 100%;
  min-width: 140px;
}

/* Input do código — mesmo tamanho e altura dos demais */
.codigo-container input {
  flex: 1;
  height: 28px;
  padding: 4px 6px;
  border: 1px solid #ccc;
  border-radius: 4px;
  box-sizing: border-box;
  font-size: 13px;
  text-align: right;
}

/* Botão "..." de consulta — estilo unificado */
.codigo-container button {
  background: linear-gradient(to bottom, #f8b15a, #f2942c);
  color: #fff;
  border: 1px solid #e08725;
  border-radius: 4px;
  width: 30px;
  height: 28px;
  font-weight: bold;
  font-size: 14px;
  cursor: pointer;
  display: flex;
  align-items: center;
  justify-content: center;
  line-height: 1;
  padding: 0;
  box-shadow: 0 1px 2px rgba(0,0,0,0.15);
  transition: background 0.2s, transform 0.05s;
}

/* Efeito hover/active */
.codigo-container button:hover {
  background: linear-gradient(to bottom, #f9c47a, #f28a2b);
}
.codigo-container button:active {
  transform: scale(0.96);
  box-shadow: 0 1px 1px rgba(0,0,0,0.25) inset;
}


/* ===== Campo de código + botão na linha de inclusão ===== */
.codigo-container-inclusao {
  display: flex;
  align-items: center;
  width: 100%;
  max-width: 120px;       /* 🔹 limite para não empurrar descrição */
  gap: 4px;
}

.codigo-container-inclusao input {
  flex: 1;
  min-width: 0;
  height: 20px;
  font-size: 12px;
  border: 1px solid #ccc;
  border-radius: 4px;
  padding: 0 4px;
  box-sizing: border-box;
}

.codigo-container-inclusao button {
  flex-shrink: 0;
  width: 22px;
  height: 20px;
  border: 1px solid #e08725;
  border-radius: 4px;
  background: linear-gradient(to bottom, #f8b15a, #f2942c);
  color: #fff;
  font-size: 12px;
  font-weight: bold;
  cursor: pointer;
  line-height: 1;
  padding: 0;
  display: flex;
  align-items: center;
  justify-content: center;
}
.codigo-container-inclusao button:hover {
  background: linear-gradient(to bottom, #f9c47a, #f28a2b);
}





/* Aplica a mesma altura dos inputs padrão */
input[type="text"], input[type="number"], select {
  height: 28px;
  padding: 4px 6px;
  font-size: 13px;
  border: 1px solid #ccc;
  border-radius: 4px;
  box-sizing: border-box;
}

/* === Corrige versão menor no rodapé de inclusão (tfoot) === */
/* ====== Linha de inclusão de item ====== */
tfoot .codigo-container {
  display: grid;
  grid-template-columns: 1fr 24px; /* input + botão fixo */
  align-items: center;
  gap: 4px;
  width: 100%;
  max-width: 130px; /* limite visual para não invadir a descrição */
}

tfoot .codigo-container input {
  height: 20px;
  font-size: 12px;
  border: 1px solid #ccc;
  border-radius: 4px;
  padding: 0 4px;
  text-align: left;
  box-sizing: border-box;
  width: 100%;
}

tfoot .codigo-container button {
  width: 24px;
  height: 20px;
  border-radius: 4px;
  border: 1px solid #e08725;
  background: linear-gradient(to bottom, #f8b15a, #f2942c);
  color: #fff;
  font-weight: bold;
  font-size: 12px;
  cursor: pointer;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 0;
}
tfoot .codigo-container button:hover {
  background: linear-gradient(to bottom, #f9c47a, #f28a2b);
}



/* Alinhamento de todas as colunas da linha 1 do cabeçalho */
.header-field.col-2,
.header-field.col-3 {
  display: flex;
  flex-direction: column;
  justify-content: flex-end;
}


/* ======= Tabela de Itens - Compacta e Uniforme ======= */
table {
  width: 100%;
  border-collapse: collapse;
  font-size: 12px;
  table-layout: fixed;
}

/* Células */
th, td {
  border-bottom: 1px solid #ddd;
  padding: 0 3px;
  height: 18px;                /* altura uniforme */
  line-height: 1;
  vertical-align: middle;
}

/* Cabeçalho */
th {
  background: #f2f2f2;
  font-weight: 600;
  text-align: center;
  border-top: 1px solid #ccc;
  padding: 2px 3px;
}

/* Colunas alinhadas */
td {
  text-align: right;
  padding: 0 3px;
}
td:nth-child(2), th:nth-child(2),
td:nth-child(3), th:nth-child(3) {
  text-align: left;
}

/* Descrição perfeitamente alinhada */
.descProduto {
  vertical-align: middle;      /* centraliza verticalmente */
  padding: 0;
  margin: 0;
  height: auto;
  line-height: 1;
  white-space: normal;         /* quebra de linha automática */
  word-wrap: break-word;
  overflow-wrap: anywhere;
}

/* ====== Ícones de ordenação ====== */
th.sortable {
  cursor: pointer;
  position: relative;
  user-select: none;
  transition: background 0.2s;
}

th.sortable .sort-icon {
  font-size: 11px;
  opacity: 0.4;
  margin-left: 3px;
}

/* Quando coluna está ordenada */
th.sorted-asc,
th.sorted-desc {
  background: #e8f0ff !important;
  color: #0d6efd;
}

th.sorted-asc, th.sorted-desc {
  background: #e7f1ff;
  color: #0a58ca;
  font-weight: 600;
  border-bottom: 2px solid #0d6efd;
}

th.sorted-asc .sort-icon,
th.sorted-desc .sort-icon {
  color: #0d6efd;
  opacity: 1;
}

/* Ícones visuais de direção */
th.sorted-asc .sort-icon::after {
  content: "▲";
  font-size: 9px;
  margin-left: 3px;
}

th.sorted-desc .sort-icon::after {
  content: "▼";
  font-size: 9px;
  margin-left: 3px;
}






/* Zebra */
tbody tr:nth-child(odd) { background: #fff; }
tbody tr:nth-child(even) { background: #f7f7f7; }

/* Hover */
tbody tr:hover { background: #f0f8ff; }

/* Linha em edição */
tr.editing {
  background-color: #fff8e1 !important;
  border-left: 3px solid #f6a44c;
}

/* Linha de inclusão (➕) */
tfoot tr:last-child td {
  padding: 0 3px;
  height: 18px;
  vertical-align: middle;
}

/* Ícone ➕ */
tfoot tr:last-child td:first-child {
  text-align: center;
  color: #107c10;
  font-size: 14px;
  vertical-align: middle;
}

/* Campo de código na inclusão (mesma altura) */

/* Botão de consulta */
.codigo-container button {
  background: linear-gradient(to bottom, #f8b15a, #f2942c);
  color: #fff;
  border: 1px solid #e08725;
  border-radius: 4px;
  width: 30px;
  height: 28px;
  font-weight: bold;
  font-size: 14px;
  cursor: pointer;
  display: flex;
  align-items: center;
  justify-content: center;
  box-shadow: 0 1px 2px rgba(0,0,0,0.15);
  transition: background 0.2s, transform 0.05s;
  line-height: 1;
  padding: 0;
}


/* Inputs da linha de inclusão */
tfoot input[type="number"], tfoot input[type="text"] {
  height: 18px !important;
  padding: 1px 3px;
  font-size: 12px;
  box-sizing: border-box;
}

/* Total geral */
tfoot td {
  font-weight: bold;
  border-top: 1px solid #bbb;
  padding-top: 2px;
}



/* Popup mensagens */
#popup {
  display: none;
  position: fixed;
  left: 50%;
  top: 50%;
  transform: translate(-50%, -50%);
  background: #107c10;
  color: #fff;
  padding: 10px 14px;
  border-radius: 8px;
  z-index: 9999;
  min-width: 220px;
  text-align: center;
  font-weight: 600;
  box-shadow: 0 8px 20px rgba(0,0,0,.15);
}
#popup.error { background: #dc3545; }
#popup.success { background: #107c10; }

.erroData {
  border: 2px solid #dc3545 !important;
  background: #ffe9ec !important;
}

/* Grid helpers */
.col-2 {grid-column: span 2;}
.col-3 {grid-column: span 3;}
.col-4 {grid-column: span 4;}
.col-5 {grid-column: span 5;}
.col-6 {grid-column: span 6;}
.col-8 {grid-column: span 8;}
.col-9 {grid-column: span 9;}
.col-12{grid-column: span 12;}

tfoot tr.totais-header td {
  background: #f1f3f6;
  border-top: 2px solid #bbb;
  padding: 6px;
  font-size: 13px;
}

tfoot tr.totais-header td:first-child {
  text-transform: uppercase;
  letter-spacing: 0.5px;
}


}


</style>




</head>

<body>

<div class="box">
  <h3 style="margin:0 0 8px;">Pedido de Vendas</h3>

<!-- AÇÕES -->
<div class="header-actions" style="margin-bottom:8px; display:flex; flex-wrap:wrap; gap:6px; align-items:center;">
  <button class="btn btn-save" type="button" onclick="salvarPedido()">💾 Salvar</button>
  <button class="btn btn-warning" type="button" onclick="copiarPedido()">📋 Copiar</button>
  <button class="btn btn-clear" type="button" onclick="novoPedido()">📄 Novo</button>
 <button class="btn" style="background:#dc3545;color:#fff;" type="button" onclick="cancelarPedido()">🛑 Cancelar</button>


  <div style="margin-left:auto;display:flex;gap:4px;align-items:center;">
    <button type="button" class="btn" style="background:#e0e0e0;color:#000;padding:4px 10px;border:1px solid #999;border-radius:4px;"
            onclick="navegarPedido('anterior', event)">◀ Anterior</button>
    <button type="button" class="btn" style="background:#e0e0e0;color:#000;padding:4px 10px;border:1px solid #999;border-radius:4px;"
            onclick="navegarPedido('proximo', event)">Próximo ▶</button>
  </div>
</div>



  <!-- CABEÇALHO -->
  <div class="header-grid">
    <div class="f-row">
        <div class="header-field col-2">
          <label>Pedido</label>
            <!-- Pedido -->
            <div class="codigo-container">
              <input id="NumPedido" type="number" placeholder="(novo)" onkeydown="enterCarregarPedido(event)" onfocus="this.select()">
              <button type="button" onclick="abrirPopupPedido()">...</button>
            </div>
        </div>
        <div class="header-field col-6">
          <label>Cliente</label>
          <div class="linha-cliente">
            <input id="CodPessoa" type="text" onkeydown="enterBuscarPessoa(event)">
            <button type="button" onclick="abrirPopupPessoa()">...</button>
            <input id="NomePessoa" class="readonly" type="text" placeholder="Razão Social" readonly>
          </div>
        </div>

      <div class="header-field col-2">
        <label>Status</label>
        <input id="SitPedidoView" class="readonly readonly-status" type="text" value="Em Aberto (A)" readonly>
        <input id="SitPedido" type="hidden" value="A">
      </div>

      <div class="header-field col-2">
        <label>Data</label>
        <input id="DtPedido" type="text" maxlength="10"
               onblur="autoFormatDate(this)"
               onkeydown="if(event.key==='Enter'||event.key==='Tab'){event.preventDefault();autoFormatDate(this); document.getElementById('CodPessoa').focus();}">
      </div>
      
    </div>

    <!-- Linha 2: Cliente / Vendedor / Mercado -->
    <div class="f-row">

        <div class="header-field col-2">
          <label>Vendedor</label>
          <?php if ($vendedor_fixo): ?>
            <input id="CodVend" type="text" class="readonly" readonly
                   value="<?=htmlspecialchars($userCodVend . ' - ' . $userVendNome)?>">
            <input type="hidden" id="CodVend_hidden" value="<?=htmlspecialchars($userCodVend)?>">
          <?php else: ?>
            <select id="CodVend">
              <option value="">(Nenhum)</option>
              <?php foreach ($vendedores as $v): ?>
                <option value="<?=htmlspecialchars($v['CodVend'])?>">
                  <?=htmlspecialchars($v['CodVend'] . ' - ' . $v['RazSoc'])?>
                </option>
              <?php endforeach; ?>
            </select>
          <?php endif; ?>
        </div>

    <div class="header-field col-2">
      <label>Mercado</label>
      <select id="CodMerc">
        <option value="">(Selecione)</option>
        <?php foreach($mercados as $m): ?>
          <option value="<?=htmlspecialchars($m['CodMerc'])?>"><?=htmlspecialchars($m['rotulo'])?></option>
        <?php endforeach; ?>
      </select>
    </div>
<div class="header-field col-4">
  <label>Condição de Pagamento</label>
  <select id="CodCond" onchange="condicaoPagamentoAlterada(this.value)">
    <option value="">(Selecione)</option>
    <?php foreach($condpagamento as $m): ?>
      <option value="<?=htmlspecialchars($m['CodCond'])?>">
        <?=htmlspecialchars($m['rotulo'])?>
      </option>
    <?php endforeach; ?>
  </select>
</div>

</div>

      <div class="header-field col-2">
        <label>Tipo de Título</label>
        <select id="TipoTitulo">
          <option value="">(Selecione)</option>
          <?php foreach($titulo as $m): ?>
            <option value="<?=htmlspecialchars($m['TipoTitulo'])?>"><?=htmlspecialchars($m['rotulo'])?></option>
          <?php endforeach; ?>
         </select>
      </div>

      <div class="header-field col-2">
        <label>Portador</label>
        <select id="CodBanco">
          <option value="">(Selecione)</option>
          <?php foreach($portador as $m): ?>
            <option value="<?=htmlspecialchars($m['CodBanco'])?>"><?=htmlspecialchars($m['rotulo'])?></option>
          <?php endforeach; ?>
         </select>
      </div>

    </div>

  </div>

  <!-- ITENS -->
  <h4 style="margin:6px 0;">Itens do Pedido</h4>
  <table>
    <thead>
      <tr>
        <th style="width:35px">#</th>
        <th class="sortable" data-col="codprod" data-type="text" style="width:120px">Código <span class="sort-icon">⇅</span></th>
        <th class="sortable" data-col="descricao" data-type="text">Descrição <span class="sort-icon">⇅</span></th>
        <th class="sortable" data-col="qty" data-type="num" style="width:90px">Qtde <span class="sort-icon">⇅</span></th>
        <th class="sortable" data-col="preco" data-type="num" style="width:90px">Preço <span class="sort-icon">⇅</span></th>
        <th class="sortable" data-col="desc" data-type="num" style="width:90px">Desc <span class="sort-icon">⇅</span></th>
        <th class="sortable" data-col="total" data-type="num" style="width:100px">Total <span class="sort-icon">⇅</span></th>
        <th style="width:70px">Ações</th>
      </tr>
    </thead>

    <tbody id="listaItens"></tbody>

<tfoot>
  <tr class="totais-header">
    <!-- agora ocupa 3 colunas: #, Código, Descrição -> título alinhado à direita -->
    <td colspan="3" style="font-weight:bold;text-align:right;">TOTAL GERAL:</td>

    <!-- Qtde (coluna 4) -->
    <td id="totalQtd" style="text-align:right;font-weight:bold;">0,0000</td>

    <!-- Preço (coluna 5) - permanece vazio pois não soma preço unitário -->
    <td></td>

    <!-- Desconto (coluna 6) -->
    <td id="totalDesc" style="text-align:right;font-weight:bold;">0,00</td>

    <!-- Total (coluna 7) -->
    <td id="totalGeral" style="text-align:right;font-weight:bold;">0,00</td>

    <!-- Ações (coluna 8) -->
    <td></td>
  </tr>
 <!-- Inclusão -->
  <tr>
    <td style="text-align:center;color:#107c10;font-size:16px;">➕</td>
    <td>
      <div class="codigo-container-inclusao">
        <input id="codprod" type="text" onkeydown="enterProduto(event)">
        <button type="button" onclick="abrirPopupProduto()">...</button>
      </div>
    </td>
    <td><span id="descricaoLabel" class="descBox"></span></td>
    <td><input id="qty" tabindex="2" type="number" step="0.0001" value="1.0000"
               onfocus="this.select()" oninput="calcTotalLinha()" onkeydown="enterProximo(event,'preco')"></td>
    <td><input id="preco" tabindex="3" type="number" step="0.01" value="0.00"
               onfocus="this.select()" oninput="calcTotalLinha()" onkeydown="enterProximo(event,'desc_vl')"></td>
    <td><input id="desc_vl" tabindex="4" type="text" value="0.00"
               onfocus="this.select()" oninput="calcTotalLinha()" onkeydown="enterIncluir(event)"></td>
    <td id="totalPrev" style="text-align:right;font-weight:600;">0,00</td>
    <td><button class="btn-icon btn-success" type="button" onclick="event.stopPropagation(); incluirItem()">✅</button></td>
  </tr>
</tfoot>

  </table>
<!-- PAGAMENTO -->
<h4 style="margin:10px 0 4px;">Pagamento</h4>
<div id="pagamentoBox" class="box" style="margin-top:6px;">
  <table id="tabelaPagamento" style="width:100%; border-collapse:collapse;">
    <thead>
      <tr>
        <th style="width:80px;">Título</th>
        <th style="width:50px;">Suf.</th>
        <th style="width:120px;">Vencimento</th>
        <th style="width:100px;">Valor</th>
        <th style="width:160px;">Tipo de Título</th>
        <th>Observações</th>
      </tr>
    </thead>
    <tbody id="listaParcelas">
      <tr><td colspan="6" style="text-align:center;color:#999;">Nenhuma parcela gerada.</td></tr>
    </tbody>
    <tfoot>
      <tr>
        <td colspan="3" style="text-align:right;font-weight:bold;">Total:</td>
        <td id="totalParcelas" style="text-align:right;font-weight:bold;">0,00</td>
        <td colspan="2"></td>
      </tr>
    </tfoot>
  </table>
</div>


</div>

<div id="popup" class="success">✅ Incluído!</div>

<script>
/* ===== Inserir variáveis vindas do PHP para o JS ===== */
const vendedorFixo  = <?= $vendedor_fixo ? 'true' : 'false' ?>;
const vendedorValor = '<?= addslashes($userCodVend) ?>';
const vendedorNome  = '<?= addslashes($userVendNome) ?>';
// Mercado nunca é fixo; somente valor padrão sugerido
const mercadoValor = <?= json_encode($mercadoPadrao) ?>;
const mercadoFixo = <?= $mercado_fixo ? 'true' : 'false' ?>;



// Reconsulta o servidor para decidir se há vendedor fixo; atualiza o campo CodVend (input ou select)
async function refreshVendedorAndApply() {
  try {
    const resp = await fetch('?action=refresh_vendedor');
    const d = await resp.json();
    if (d.status !== 'ok') return;

    // Elementos possíveis
    const elSelect = document.getElementById('CodVend');
    // Se veio vendedor fixo
    if (d.vendedor_fixo) {
      // Se é SELECT, substituímos por um input readonly para exibir "COD - NOME"
      if (elSelect && elSelect.tagName === 'SELECT') {
        // replace select by input (visual) while keeping hidden field if needed
        const parent = elSelect.parentNode;
        const input = document.createElement('input');
        input.id = 'CodVend';
        input.type = 'text';
        input.className = 'readonly';
        input.readOnly = true;
        input.value = d.CodVend + ' - ' + (d.RazSoc || '');
        // keep hidden field with pure code value
        const hidden = document.createElement('input');
        hidden.type = 'hidden';
        hidden.id = 'CodVend_hidden';
        hidden.value = d.CodVend;

        // replace select with input+hidden
        parent.replaceChild(input, elSelect);
        if (!document.getElementById('CodVend_hidden')) parent.appendChild(hidden);
      } else if (elSelect && elSelect.tagName === 'INPUT') {
        elSelect.value = d.CodVend + ' - ' + (d.RazSoc || '');
        elSelect.readOnly = true;
        elSelect.classList.add('readonly');
        // ensure hidden exists
        if (!document.getElementById('CodVend_hidden')) {
          const hidden = document.createElement('input');
          hidden.type = 'hidden'; hidden.id = 'CodVend_hidden'; hidden.value = d.CodVend;
          elSelect.parentNode.appendChild(hidden);
        } else {
          document.getElementById('CodVend_hidden').value = d.CodVend;
        }
      }
    } else {
      // Não é fixo: garantir que exista um SELECT e popular com as opções retornadas
      if (!elSelect || elSelect.tagName !== 'SELECT') {
        // recria um select no local do elemento atual (se era input)
        const existing = document.getElementById('CodVend');
        const parent = existing ? existing.parentNode : null;
        if (parent) {
          const sel = document.createElement('select');
          sel.id = 'CodVend';
          parent.replaceChild(sel, existing);
        }
      }
      const sel = document.getElementById('CodVend');
      if (!sel) return;
      // limpar e popular
      sel.innerHTML = '<option value="">(Nenhum)</option>';
      (d.vendedores||[]).forEach(v=>{
        const opt = document.createElement('option');
        opt.value = v.CodVend;
        opt.text = v.CodVend + ' - ' + v.RazSoc;
        sel.appendChild(opt);
      });
      sel.disabled = false;
      // remove hidden codVend se existir
      const hid = document.getElementById('CodVend_hidden');
      if (hid) hid.remove();
    }
  } catch (err) {
    console.error('Erro refreshVendedorAndApply:', err);
  }
}



/* ============================
   ENTER NO CAMPO NumPedido
   ============================ */
function enterCarregarPedido(e) {
  if (e.key === 'Enter' || e.key === 'Tab') {
    e.preventDefault();
    const numPedidoEl = document.getElementById('NumPedido');
    const num = parseInt(numPedidoEl.value || '0', 10);
    if (num > 0) {
      carregarPedido(); // ✅ Chama a função que busca no backend
    } else {
      showPopup('⚠️ Informe um número de pedido válido.', 'error');
      numPedidoEl.focus();
      numPedidoEl.select();
    }
  }
}

/* ====== Popup util ====== */
function showPopup(m,type='success'){
  const p=document.getElementById('popup');
  p.classList.remove('success','error');
  p.classList.add(type==='error'?'error':'success');
  p.innerText=m;
  p.style.display='block';
  setTimeout(()=>p.style.display='none',1400);
}

/* ====== Status ====== */
const statusMap = {
  'A':'Em Aberto (A)',
  'B':'Bloqueado (B)',
  'C':'Cancelado (C)',  // ✅ importante
  'F':'Faturado (F)',
  'O':'Orçamento (O)'
};

function setStatus(code){
  document.getElementById('SitPedido').value = code||'A';
  document.getElementById('SitPedidoView').value = statusMap[code||'A']||code||'A';
  habilitarMercadoPorStatus(code||'A');
  aplicarPermissoesPorStatus(code||'A');  // 🔹 nova linha
}

/* ============================================================
   BLOQUEIO GLOBAL DE EDIÇÃO POR STATUS DO PEDIDO
   ============================================================ */
/* ============================================================
   BLOQUEIO GLOBAL DE EDIÇÃO POR STATUS DO PEDIDO
   ============================================================ */
function aplicarPermissoesPorStatus(sit) {
  const isAberto = (sit === 'A');
  const isCancelado = (sit === 'C');

  // Campos de cabeçalho
  document.getElementById('DtPedido').readOnly = !isAberto;
  document.getElementById('CodCond').disabled = !isAberto;
  document.getElementById('TipoTitulo').disabled = !isAberto;
  document.getElementById('CodBanco').disabled = !isAberto;

  // Campo Mercado (mantém regra própria)
  const selMerc = document.getElementById('CodMerc');
  if (selMerc) selMerc.disabled = !isAberto;

  // Botão Salvar
  const btnSalvar = document.querySelector('.btn.btn-save');
  if (btnSalvar) {
    btnSalvar.disabled = !isAberto;
    btnSalvar.style.display = isAberto ? 'inline-flex' : 'none';
  }

  // Botão Cancelar — fica oculto se já estiver cancelado
  const btnCancelar = document.querySelector('button[onclick*="cancelarPedido"]');
  if (btnCancelar) {
    if (isCancelado) {
      btnCancelar.style.display = 'none';
    } else {
      btnCancelar.style.display = 'inline-flex';
      btnCancelar.disabled = !isAberto;
    }
  }

  // Botão Copiar e Novo — sempre visíveis
  const btnCopiar = document.querySelector('button[onclick*="copiarPedido"]');
  const btnNovo = document.querySelector('button[onclick*="novoPedido"]');
  [btnCopiar, btnNovo].forEach(b => { if (b) b.style.display = 'inline-flex'; });

  // Linha de inclusão de item (tfoot)
  const inclusaoInputs = document.querySelectorAll('tfoot input, tfoot button');
  inclusaoInputs.forEach(el => {
    el.disabled = !isAberto;
    el.closest('tr').style.display = isAberto ? '' : 'none';
  });

  // Botões de edição/exclusão dos itens (tbody)
  document.querySelectorAll('#listaItens button').forEach(btn => {
    btn.disabled = !isAberto;
    btn.style.display = isAberto ? 'inline-flex' : 'none';
  });

  // Estilo visual readonly
  document.querySelectorAll('input, select, textarea').forEach(el => {
    if (!isAberto) el.classList.add('readonly');
    else el.classList.remove('readonly');
  });

  // Rodapé (TOTAL) continua sempre visível
  document.getElementById('totalGeral').parentElement.parentElement.style.display = '';

  // Feedback visual de status
  const statusField = document.getElementById('SitPedidoView');
  if (statusField) {
    if (isCancelado) {
      statusField.style.background = '#ffe0e0';
      statusField.style.color = '#a00';
    } else if (!isAberto) {
      statusField.style.background = '#f2f2f2';
      statusField.style.color = '#333';
    } else {
      statusField.style.background = '#fff';
      statusField.style.color = '#000';
    }
  }
}



function habilitarMercadoPorStatus(sit) {
  const sel = document.getElementById('CodMerc');
  if (!sel) return;
  sel.disabled = (sit !== 'A'); // habilita somente em Aberto
}



/* ====== Datas inteligentes (mantido) ====== */
function parseSmartDate(input){
  if(!input){ return null; }
  let v = String(input).trim();
  if(v===''){ return null; }
  const today = new Date();
  const pad2 = n => String(n).padStart(2,'0');
  const toBR = (d,m,y)=> `${pad2(d)}/${pad2(m)}/${String(y).padStart(4,'0')}`;
  const toISO= (d,m,y)=> `${String(y).padStart(4,'0')}-${pad2(m)}-${pad2(d)}`;
  if(/^h([+-]\d+)?$/i.test(v)){
    let dias = 0;
    const m = v.match(/([+-]\d+)/);
    if(m){ dias = parseInt(m[1],10)||0; }
    const dt = new Date(today.getFullYear(), today.getMonth(), today.getDate()+dias);
    const d=dt.getDate(), mth=dt.getMonth()+1, y=dt.getFullYear();
    return {br:toBR(d,mth,y), iso:toISO(d,mth,y)};
  }
  const parts = v.split(/\D+/).filter(x=>x!=='');
  const digits = v.replace(/\D+/g,'');
  const currentY = today.getFullYear();
  const currentM = today.getMonth()+1;
  let d=null,m=null,y=null;
  if(parts.length===3){
    d = parseInt(parts[0],10); m = parseInt(parts[1],10); y = parts[2];
    if(y.length===2) y = 2000 + parseInt(y,10); else y = parseInt(y,10);
  } else if(parts.length===2){
    d = parseInt(parts[0],10); m = parseInt(parts[1],10); y = currentY;
  } else if(parts.length===1 && /\D/.test(v)){
    return null;
  } else {
    switch(digits.length){
      case 8: d = parseInt(digits.slice(0,2),10); m = parseInt(digits.slice(2,4),10); y = parseInt(digits.slice(4,8),10); break;
      case 6: d = parseInt(digits.slice(0,2),10); m = parseInt(digits.slice(2,4),10); y = 2000 + parseInt(digits.slice(4,6),10); break;
      case 4: d = parseInt(digits.slice(0,2),10); m = parseInt(digits.slice(2,4),10); y = currentY; break;
      case 3: d = parseInt(digits.slice(0,2),10); m = parseInt(digits.slice(2,3),10); y = currentY; break;
      case 2: d = parseInt(digits,10); m = currentM; y = currentY; break;
      case 1: d = parseInt(digits,10); m = currentM; y = currentY; break;
      default: return null;
    }
  }
  if(!d || !m || !y) return null;
  if(m<1||m>12) return null;
  if(d<1||d>31) return null;
  const dt = new Date(y, m-1, d);
  if(dt.getFullYear()!==y || (dt.getMonth()+1)!==m || dt.getDate()!==d) return null;
  const br = `${String(d).padStart(2,'0')}/${String(m).padStart(2,'0')}/${String(y).padStart(4,'0')}`;
  const iso = `${String(y).padStart(4,'0')}-${String(m).padStart(2,'0')}-${String(d).padStart(2,'0')}`;
  return {br, iso};
}

/* ============================================================
   Função unificada de formatação de datas (autoFormatDate)
   Aceita: H, H+, H-, H+N, H-N, dd/mm, dd/mm/yyyy, yyyy-mm-dd
   Formato final exibido: dd/mm/yyyy
   ============================================================ */
function autoFormatDate(input, callback) {
  let valor = (input.value || '').trim().toUpperCase();
  if (!valor) return;

  const hoje = new Date();

  const formatarBR = d => {
    const dia = d.getDate().toString().padStart(2, '0');
    const mes = (d.getMonth() + 1).toString().padStart(2, '0');
    const ano = d.getFullYear();
    return `${dia}/${mes}/${ano}`;
  };

  const brParaISO = br => {
    const [d, m, y] = br.split(/[\/-]/);
    return `${y}-${m.padStart(2,'0')}-${d.padStart(2,'0')}`;
  };

  // --- H, H+, H-, H+N, H-N ---
  const regex = /^H([+-]\d+)?$/;
  const match = valor.match(regex);
  if (match) {
    let dias = 0;
    if (match[1]) dias = parseInt(match[1], 10);
    hoje.setDate(hoje.getDate() + dias);
    valor = formatarBR(hoje);
  } 
  // --- dd/mm/yyyy ou dd-mm-yyyy ---
  else if (/^\d{2}[\/-]\d{2}[\/-]\d{4}$/.test(valor)) {
    valor = valor.replace(/-/g, '/');
  } 
  // --- dd/mm ou dd-mm (ano atual) ---
  else if (/^\d{2}[\/-]\d{2}$/.test(valor)) {
    const [d, m] = valor.split(/[\/-]/);
    const y = new Date().getFullYear();
    valor = `${d}/${m}/${y}`;
  } 
  // --- yyyy-mm-dd ---
  else if (/^\d{4}[\/-]\d{2}[\/-]\d{2}$/.test(valor)) {
    const [y, m, d] = valor.split(/[\/-]/);
    valor = `${d}/${m}/${y}`;
  }

  // Aplica formatação final no campo
  input.value = valor;

  // Retorna no formato ISO, caso precise usar internamente
  const valorISO = brParaISO(valor);

  // Executa callback, se informado (ex: atualizar parcela)
  if (typeof callback === 'function') callback(valorISO);
}

function brToIso(str){
  if(!str) return '';
  const m = String(str).match(/^(\d{2})\/(\d{2})\/(\d{4})$/);
  if(!m) return '';
  return `${m[3]}-${m[2]}-${m[1]}`;
}

/* ====== POPUP produtos ====== */
function abrirPopupProduto() {
  const codMerc = document.getElementById('CodMerc')?.value || ''; // mercado selecionado
  const filtro  = encodeURIComponent(document.getElementById('codprod').value || '');
  
  if (!codMerc) {
    alert('⚠️ Selecione primeiro o Mercado antes de buscar o produto.');
    return;
  }

  // Monta URL com mercado e filtro (se houver)
  let url = 'popup_produtos.php?mercado=' + encodeURIComponent(codMerc);
  if (filtro) url += '&filtro=' + filtro;

  // Abre popup centralizado e responsivo
  window.open(url, 'popup', 'width=850,height=600,scrollbars=yes,resizable=yes');
}

document.addEventListener('keydown',e=>{ if(e.key==='F3'){ e.preventDefault(); abrirPopupProduto(); } });
/* ====== RECEBE PRODUTO DO POPUP ====== */
function selecionarProduto(cod, desc, preco) {
  const codEl  = document.getElementById('codprod');
  const descEl = document.getElementById('descricaoLabel');
  const precoEl = document.getElementById('preco');
  const qtyEl  = document.getElementById('qty');

  if (codEl) codEl.value = cod;
  if (descEl) descEl.innerText = desc;

  // 🔹 Se o popup trouxe preço válido, aplica direto
  if (preco && !isNaN(preco) && parseFloat(preco) > 0) {
    precoEl.value = parseFloat(preco).toFixed(2);
  } else {
    // 🔹 Se não veio preço, busca via AJAX (igual ao Enter)
    const codMerc = document.getElementById('CodMerc')?.value || '';
    fetch(`?action=verifica_produto&cod=${encodeURIComponent(cod)}&mercado=${encodeURIComponent(codMerc)}`)
      .then(r => r.json())
      .then(d => {
        if (d.status === 'ok' && d.preco) {
          precoEl.value = parseFloat(d.preco).toFixed(2);
        } else {
          precoEl.value = '0.00';
        }
        calcTotalLinha?.();
      })
      .catch(() => {
        precoEl.value = '0.00';
      });
  }

  // 🔹 Atualiza total da linha
  calcTotalLinha?.();

  // 🔹 Foca na quantidade
  if (qtyEl) {
    qtyEl.focus();
    qtyEl.select();
  }
}


/* ====== POPUP pessoa (cliente) ====== */
function abrirPopupPessoa(){
  const filtro = encodeURIComponent(document.getElementById('CodPessoa').value);
  // se vendedor fixo, passe codvend para o popup (para filtrar os clientes lá)
  const codvend = vendedorFixo ? vendedorValor : (document.getElementById('CodVend') ? document.getElementById('CodVend').value : '');
  const url = 'popup_pessoa.php' + (filtro ? '?filtro=' + filtro : '') + (codvend ? (filtro ? '&codvend=' : '?codvend=') + encodeURIComponent(codvend) : '');
  window.open(url,'popup','width=900,height=600');
}
document.addEventListener('keydown',e=>{ if(e.key==='F4'){ e.preventDefault(); abrirPopupPessoa(); } });

function selecionarPessoa(cod, nome, codmerc='', codvend=''){
  CodPessoa.value = cod||'';
  NomePessoa.value = nome||'';
  if(codvend && !vendedorFixo){ document.getElementById('CodVend').value = codvend; }
  // preencher CodMerc do cliente (se existir) somente se mercado não for fixo
  if(codmerc && !mercadoFixo){
    const sel = document.getElementById('CodMerc');
    if([...sel.options].some(o=>o.value===codmerc)){ sel.value = codmerc; }
  }
}

/* ===== Buscar cliente por código exato ===== */
function enterBuscarPessoa(e){
  if(e.key==='Enter' || e.key==='Tab'){
    e.preventDefault();
    const cod = CodPessoa.value.trim();
    if(!cod){ abrirPopupPessoa(); return; }

    fetch('?action=verifica_pessoa&cod='+encodeURIComponent(cod))
      .then(r=>r.json())
      .then(d=>{
        if(d.status==='ok'){
          NomePessoa.value = d.RazSoc || '';
          if(d.CodVend && !vendedorFixo){
            const cv = document.getElementById('CodVend');
            if(cv) cv.value = d.CodVend;
          }
          if(d.CodMerc && !mercadoFixo){
            const cm = document.getElementById('CodMerc');
            if(cm && [...cm.options].some(o=>o.value===d.CodMerc)){
              cm.value = d.CodMerc;
            }
          }
        } else {
          NomePessoa.value = '';
          showPopup('⚠️ Cliente não encontrado', 'error');
        }
      })
      .catch(err=>{
        console.error('Erro buscar pessoa:', err);
        showPopup('❌ Erro ao buscar cliente', 'error');
      });
  }
}


/* ============================
   PESQUISA DE PEDIDO (popup)
   ============================ */
function abrirPopupPedido() {
  const filtro = encodeURIComponent(document.getElementById('NumPedido').value || '');
  window.open('popup_pedidos.php' + (filtro ? '?filtro=' + filtro : ''), 'popupPedido', 'width=900,height=600');
}

document.addEventListener('keydown', (e) => {
  // tecla F2 abre popup de pedidos
  if (e.key === 'F2') {
    e.preventDefault();
    abrirPopupPedido();
  }
});

/* Função chamada pelo popup para selecionar o pedido e carregá-lo */
function selecionarPedido(codPedido) {
  if (!codPedido) return;
  document.getElementById('NumPedido').value = codPedido;
  carregarPedido();
}




/* ====== CABEÇALHO: Salvar / Novo / Copiar etc. ====== */
function coletarCabecalhoForm(){
  const isoOrEmpty = (el)=>{
    if(!el.value.trim()){
      if(el.id==='DtPedido'){ const out = parseSmartDate('H'); return out? out.iso : ''; }
      return '';
    }
    const iso = el.dataset.iso || brToIso(el.value.trim());
    return iso || '';
  };

  // Para campos fixos/hiddens: usar hidden quando existir
  const codVendVal = vendedorFixo ? vendedorValor : (document.getElementById('CodVend') ? document.getElementById('CodVend').value : '');
    const codMercSel = document.getElementById('CodMerc');
    const codMercVal = (codMercSel && codMercSel.value) ? codMercSel.value : (mercadoValor || '');


  return {
    NumPedido:    (NumPedido.value||'').trim(),
    SitPedido:    (document.getElementById('SitPedido').value||'A'),
    CodPessoa:    (CodPessoa.value||'').trim(),
    TipoPedido:   'V',
    CodNatureza:  '',
    CodVend:      codVendVal,
    DtPedido:     isoOrEmpty(DtPedido),
    CodMerc:      codMercVal,
    CodCond:      (CodCond.value||'').trim(),
    TipoTitulo:   (TipoTitulo.value||'').trim(),
    CodBanco:     (CodBanco.value||'').trim(),
  };
}

/* ====== Salvar ====== */
async function salvarPedido(){
  // Valida DtPedido (se preenchido)
  if(DtPedido.value.trim()!==''){
    const p = parseSmartDate(DtPedido.value.trim());
    if(!p){
      DtPedido.classList.add('erroData');
      showPopup('📅 Data inválida: ajuste antes de salvar','error');
      DtPedido.focus(); DtPedido.select();
      return;
    } else {
      DtPedido.value = p.br; DtPedido.dataset.iso = p.iso;
    }
  } else {
    const out = parseSmartDate('H');
    if(out){ DtPedido.value = out.br; DtPedido.dataset.iso = out.iso; }
  }

  // CodMerc obrigatório
  const hdr = coletarCabecalhoForm();
  if(!hdr.CodMerc){
    showPopup('⚠️ Selecione o Mercado antes de salvar.','error');
    document.getElementById('CodMerc')?.focus();
    return;
  }

  const fd = new FormData();
  Object.entries(hdr).forEach(([k,v])=>fd.append(k,v));

  // Ordem exibida dos itens
  const ordemIds = getSorted(itensCache).map(x=>x.id);
  fd.append('ordem', JSON.stringify(ordemIds));

  // ✅ Envia as parcelas do pagamento
  const parcelas_json = JSON.stringify(parcelasCache || []);
  fd.append('parcelas_json', parcelas_json);
  console.log('📤 Enviando parcelas:', parcelas_json);

  try {
    const resp = await fetch('?action=salvar_pedido', { method:'POST', body:fd });
    const d = await resp.json();

 if (d.status === 'ok') {
  NumPedido.value = d.NumPedido;
  itensCache = d.itens.slice();
  renderItens(getSorted(itensCache));
  totalGeral.innerText = d.totalGeral;
  showPopup('💾 Pedido ' + d.NumPedido + ' salvo com sucesso');

  // 🔒 Travar cliente após 1º salvamento
  habilitarClientePorNumero(d.NumPedido);

  // ✅ Atualiza grid de pagamento com o que foi gravado no banco
  if (Array.isArray(d.parcelas)) {
    parcelasCache = d.parcelas.map(p => ({
      Parcela: parseInt(p.Parcela),
      Titulo: p.Titulo,
      Sufixo: p.Sufixo,
      DtVenc: p.DtVenc,
      ValParc: p.ValParc,
      TipoTitulo: p.TipoTitulo || '',
      Obs: p.Obs || ''
    }));
    renderParcelas(parcelasCache);
  }
}
 else {
      if(d.msg){ showPopup('❌ '+d.msg,'error'); }
      else{ showPopup('❌ Erro ao salvar','error'); }
    }
  } catch (err) {
    console.error('Erro fetch salvar:', err);
    showPopup('❌ Erro ao salvar (ver console)','error');
  }
}



/* ============================
   FUNÇÕES DE NAVEGAÇÃO
   ============================ */

async function navegarPedido(dir, ev) {
  if (ev) ev.preventDefault();
  const n = parseInt(document.getElementById('NumPedido').value || '0', 10) || 0;

  try {
    const resp = await fetch(`?action=navegar_pedido&dir=${encodeURIComponent(dir)}&num=${encodeURIComponent(n)}`);
    const d = await resp.json();

    if (d.status === 'ok' && d.num) {
      document.getElementById('NumPedido').value = d.num;
      await carregarPedido();
    } else {
      showPopup('⚠️ ' + (d.msg || 'Nenhum pedido encontrado'), 'error');
    }
  } catch (err) {
    console.error('Erro navegar pedido:', err);
    showPopup('❌ Erro ao navegar pedido', 'error');
  }
}


/* ============================
   ATALHOS DE TECLADO
   ============================ */
// Alt + ←  →  (navegar entre pedidos)
document.addEventListener('keydown', (e) => {
  if (e.altKey && !e.shiftKey && !e.ctrlKey) {
    const key = e.key.toLowerCase();
    if (key === 'arrowleft') {
      e.preventDefault();
      navegarPedido('anterior', e);
    } else if (key === 'arrowright') {
      e.preventDefault();
      navegarPedido('proximo', e);
    }
  }
});




/* ===== COPIAR PEDIDO (usa add_item_ajax no servidor) ===== */
async function copiarPedido() {
  const nAtual = NumPedido.value.trim();
  if (!nAtual) {
    showPopup('⚠️ Nenhum pedido carregado para copiar', 'error');
    return;
  }
  if (!confirm('Deseja copiar o pedido nº ' + nAtual + ' para um novo pedido?')) return;

  const cab = coletarCabecalhoForm();
  NumPedido.value = '';
  setStatus('A');
  document.getElementById('SitPedidoView').value = 'Em Aberto (A)';

  if (!itensCache.length) {
    showPopup('⚠️ Pedido não possui itens para copiar', 'error');
    return;
  }

  // Limpa sessão no servidor
  await fetch('?action=limpar_itens');

  // Reinsere cada item na sessão via add_item_ajax
  for (const it of itensCache) {
    const fd = new FormData();
    fd.append('codprod', it.codprod);
    fd.append('descricao', it.descricao);
    fd.append('qty', it.qty);
    fd.append('preco', it.preco);
    fd.append('desc_vl', it.desc);
    await fetch('?action=add_item_ajax', { method: 'POST', body: fd });
  }

  // Re-renderiza localmente
  renderItens(getSorted(itensCache));
  totalGeral.innerText = itensCache.reduce((a, b) => a + parseFloat(b.total || 0), 0).toLocaleString('pt-BR',{minimumFractionDigits:2});
  showPopup('📋 Copiado para novo pedido');
}


/* ===== Atalhos: Alt+A = Anterior, Alt+P = Proximo ===== */
document.addEventListener('keydown', function(e){
  if(e.altKey && !e.shiftKey && !e.ctrlKey){
    const key = (e.key || '').toLowerCase();
    if(key === 'a'){ e.preventDefault(); navegarPedido('anterior', e); }
    if(key === 'p'){ e.preventDefault(); navegarPedido('proximo', e); }
  }
});


/* ====== ITENS e renderização (mantido) ====== */
function enterProduto(e) {
  if (e.key === 'Enter' || e.key === 'Tab') {
    e.preventDefault();

    const cod = document.getElementById('codprod').value.trim();
    const codMerc = document.getElementById('CodMerc')?.value || '';
    const precoInput = document.getElementById('preco');
    const descricaoLabel = document.getElementById('descricaoLabel');
    const qty = document.getElementById('qty');

    if (!cod) return;

    fetch(`?action=verifica_produto&cod=${encodeURIComponent(cod)}&mercado=${encodeURIComponent(codMerc)}`)
      .then(r => r.json())
      .then(d => {
        if (d.status === 'ok') {
          // 🟩 Preenche a descrição do produto
          descricaoLabel.innerText = d.descprod || '';

          // 🟨 Define o preço (ou 0.00 se não existir)
          if (d.preco && d.preco > 0) {
            precoInput.value = parseFloat(d.preco).toFixed(2);
          } else {
            precoInput.value = '0.00'; // mostra 0.00 em vez de deixar em branco
          }

          // Atualiza total da linha
          calcTotalLinha();

          // Foco na quantidade
          qty.focus();
          qty.select();
        } else {
          // 🟥 Produto não encontrado — limpa tudo
          descricaoLabel.innerText = '';
          precoInput.value = '0.00';
          showPopup('⚠️ Produto não encontrado', 'error');
        }
      })
      .catch(err => {
        console.error('Erro ao buscar produto:', err);
        precoInput.value = '0.00'; // em caso de erro
        showPopup('❌ Erro ao consultar produto', 'error');
      });
  }
}




function enterProximo(e,proximo){
  if(e.key==='Enter'||e.key==='Tab'){ e.preventDefault(); const el=document.getElementById(proximo); if(el){ el.focus(); el.select(); } }
}
function enterIncluir(e){ if(e.key==='Enter'||e.key==='Tab'){ e.preventDefault(); incluirItem(); } }

function parseDesconto(v,p){
  v=(v||'').trim(); let val=0;
  if(v.endsWith('%')){
    let perc=parseFloat(v.replace('%','').replace(',','.'))||0;
    if(perc<0) perc=0; if(perc>100) perc=100;
    val=p*perc/100;
  }else{
    val=parseFloat(v.replace(',','.'))||0;
    if(val<0) val=0;
    if(val>p) val=p;
  }
  return val;
}
function calcTotalLinha(){
  const q=parseFloat(qty.value)||0;
  const p=parseFloat(preco.value)||0;
  const d=parseDesconto(desc_vl.value,p);
  totalPrev.innerText=((p-d)*q).toLocaleString('pt-BR',{minimumFractionDigits:2});
}

let itensCache = <?=json_encode($pedido['detalhes'])?>;


/* ============================
   INCLUIR ITEM (robusto)
   ============================ */
async function incluirItem() {
  // valida campos mínimos
  const cod = (document.getElementById('codprod')?.value || '').trim();
  const desc = (document.getElementById('descricaoLabel')?.innerText || '').trim();
  const qtyEl = document.getElementById('qty');
  const precoEl = document.getElementById('preco');
  const descEl = document.getElementById('desc_vl');

  if (!cod) { showPopup('⚠️ Informe o código do produto', 'error'); document.getElementById('codprod')?.focus(); return; }
  if (!desc) { showPopup('⚠️ Produto sem descrição', 'error'); return; }
  const qty = parseFloat(qtyEl?.value || '0') || 0;
  if (qty <= 0) { showPopup('⚠️ Quantidade deve ser maior que zero', 'error'); qtyEl?.focus(); return; }
    const preco = parseFloat(precoEl?.value || '0') || 0;

    // 🔹 Verifica preço mínimo antes de incluir
    const codMerc = document.getElementById('CodMerc')?.value || '';
    try {
      const respMin = await fetch(`?action=verifica_produto&cod=${encodeURIComponent(cod)}&mercado=${encodeURIComponent(codMerc)}`);
      const dMin = await respMin.json();
      if (dMin.status === 'ok' && dMin.precomin > 0 && preco < dMin.precomin) {
        showPopup(`⚠️ Valor abaixo do mínimo. Valor mínimo aceito: R$ ${dMin.precomin.toFixed(2)}`, 'error');
        precoEl.value = dMin.precomin.toFixed(2);
        precoEl.focus();
        precoEl.select();
        return;
      }
    } catch (err) {
      console.warn('Falha ao verificar preço mínimo:', err);
    }


  // calcula desconto já convertido
  const parseDescontoLocal = (v, p) => {
    v = (v||'').toString().trim();
    if (v.endsWith('%')) {
      let perc = parseFloat(v.replace('%','').replace(',','.'))||0;
      perc = Math.max(0, Math.min(100, perc));
      return p * perc / 100;
    }
    let val = parseFloat(v.replace(',','.'))||0;
    if (val < 0) val = 0;
    if (val > p) val = p;
    return val;
  };
  const desconto = parseDescontoLocal(descEl?.value || '0', preco);

  // botão de incluir (se existir)
  const botao = document.querySelector('tfoot button.btn-icon.btn-success') || null;
  if (botao) { botao.disabled = true; }

  const fd = new FormData();
  fd.append('codprod', cod);
  fd.append('descricao', desc);
  fd.append('qty', qty.toFixed(4));
  fd.append('preco', preco.toFixed(2));
  fd.append('desc_vl', desconto.toFixed(2));

  try {
    const resp = await fetch('?action=add_item_ajax', { method: 'POST', body: fd });
    const data = await resp.json();
    if (data.status === 'ok') {
      itensCache = data.itens.slice();
      // garante estado correto ao abrir a página
        renderItens(getSorted(itensCache));

        // Recarrega vendedor (substitui select por input se necessário) e aplica padrões iniciais
        refreshVendedorAndApply().catch(err => console.error('refresh vendedor init:', err));

        // garante que o campo cliente esteja habilitado para novo pedido inicialmente
        habilitarClientePorNumero(0);

      document.getElementById('totalGeral').innerText = data.totalGeral;
      showPopup('✅ Incluído');
      // reset campos
      document.getElementById('codprod').value = '';
      document.getElementById('descricaoLabel').innerText = '';
      qtyEl.value = '1.0000';
      precoEl.value = '0.00';
      descEl.value = '0.00';
      document.getElementById('totalPrev').innerText = '0,00';
      document.getElementById('codprod').focus();
      document.getElementById('codprod').select();
    } else {
      showPopup('❌ ' + (data.msg || 'Erro ao incluir item'), 'error');
      console.warn('add_item_ajax resposta:', data);
    }
  } catch (err) {
    console.error('Erro fetch add_item_ajax:', err);
    showPopup('❌ Erro ao incluir (ver console)', 'error');
  } finally {
    if (botao) { botao.disabled = false; }
  }
}

/* ============================
   EXCLUIR PEDIDO (cliente)
   ============================ */
async function excluirPedido() {
  const num = parseInt(document.getElementById('NumPedido').value || '0', 10);
  if (!num) { showPopup('⚠️ Informe o número do pedido para excluir', 'error'); document.getElementById('NumPedido').focus(); return; }

  if (!confirm('Tem certeza que deseja EXCLUIR o pedido nº ' + num + ' ? Esta ação não pode ser desfeita.')) return;

  // botão Excluir se existir
  const btn = document.querySelector('.header-actions button[onclick*="excluirPedido"]') || null;
  if (btn) btn.disabled = true;

  try {
    const resp = await fetch(`?action=excluir_pedido&numpedido=${encodeURIComponent(num)}`, { method: 'GET' });
    const d = await resp.json();
    if (d.status === 'ok') {
      // limpa tela / sessão de itens
      document.getElementById('NumPedido').value = '';
      document.getElementById('NomePessoa').value = '';
      document.getElementById('CodPessoa').value = '';
      document.getElementById('DtPedido').value = '';
      // limpa itens locais
      itensCache = [];
      renderItens(getSorted(itensCache));
      document.getElementById('totalGeral').innerText = '0,00';
      showPopup('🗑️ Pedido excluído');
    } else {
      showPopup('❌ ' + (d.msg || 'Erro ao excluir pedido'), 'error');
      console.warn('excluir_pedido resposta:', d);
    }
  } catch (err) {
    console.error('Erro excluir_pedido:', err);
    showPopup('❌ Erro ao excluir (ver console)', 'error');
  } finally {
    if (btn) btn.disabled = false;
  }
}

/* ============================
   CANCELAR PEDIDO (cliente)
   ============================ */
async function cancelarPedido() {
  const num = parseInt(document.getElementById('NumPedido').value || '0', 10);
  if (!num) {
    showPopup('⚠️ Informe o número do pedido para cancelar', 'error');
    document.getElementById('NumPedido').focus();
    return;
  }

  if (!confirm(`Tem certeza que deseja CANCELAR o pedido nº ${num}?`)) return;

  const btn = document.querySelector('.header-actions button[onclick*="cancelarPedido"]') || null;
  if (btn) btn.disabled = true;

  try {
    const resp = await fetch(`?action=cancelar_pedido&numpedido=${encodeURIComponent(num)}`, { method: 'GET' });
    const d = await resp.json();

    if (d.status === 'ok') {
      setStatus('C');
      showPopup(`🛑 Pedido ${num} cancelado`);
    } else {
      showPopup('❌ ' + (d.msg || 'Erro ao cancelar pedido'), 'error');
      console.warn('cancelar_pedido resposta:', d);
    }
  } catch (err) {
    console.error('Erro cancelar_pedido:', err);
    showPopup('❌ Erro ao cancelar (ver console)', 'error');
  } finally {
    if (btn) btn.disabled = false;
  }
}


function resetCampos(){
  codprod.value=''; descricaoLabel.innerText='';
  qty.value='1.0000'; preco.value='0.00'; desc_vl.value='0.00';
  totalPrev.innerText='0,00';
  codprod.focus(); codprod.select();
}

let currentSort = { col:null, dir:'asc' };
function getSorted(list){
  if(!currentSort.col) return list.slice();
  const col = currentSort.col;
  const dir = currentSort.dir === 'asc' ? 1 : -1;
  return list.slice().sort((a,b)=>{
    let va = a[col], vb = b[col];
    if(col==='codprod' || col==='descricao'){
      va = (va??'').toString().toLowerCase();
      vb = (vb??'').toString().toLowerCase();
      return va.localeCompare(vb,'pt-BR') * dir;
    }else{
      va = parseFloat(va)||0; vb = parseFloat(vb)||0;
      return (va<vb?-1:va>vb?1:0) * dir;
    }
  });
}
function applySortHeader(){
  document.querySelectorAll('th.sortable').forEach(th=>{
    th.classList.remove('sorted-asc','sorted-desc');
    const col = th.getAttribute('data-col');
    if(currentSort.col === col){
      th.classList.add(currentSort.dir==='asc'?'sorted-asc':'sorted-desc');
    }
  });
}
document.querySelectorAll('th.sortable').forEach(th=>{
  th.addEventListener('click', (ev)=>{
    if(ev.target.closest('input,button,select,textarea')) return;
    const col = th.getAttribute('data-col');
    cancelEditIfAny();
    if(currentSort.col === col){
      currentSort.dir = (currentSort.dir==='asc'?'desc':'asc');
    }else{
      currentSort.col = col;
      currentSort.dir = 'asc';
    }
    applySortHeader();
    renderItens(getSorted(itensCache));
  });
});

function renderItens(it){
  const tb=document.getElementById('listaItens');
  if(!it.length){tb.innerHTML='<tr><td colspan="8">Nenhum item.</td></tr>';return;}
  tb.innerHTML=it.map((e,i)=>`
  <tr id="linha_${e.id}">
    <td>${i+1}</td>
    <td>${e.codprod}</td>
    <td class="descProduto">${e.descricao}</td>
    <td>${parseFloat(e.qty).toLocaleString('pt-BR',{minimumFractionDigits:4})}</td>
    <td>${parseFloat(e.preco).toLocaleString('pt-BR',{minimumFractionDigits:2})}</td>
    <td>${parseFloat(e.desc).toLocaleString('pt-BR',{minimumFractionDigits:2})}</td>
    <td>${parseFloat(e.total).toLocaleString('pt-BR',{minimumFractionDigits:2})}</td>
    <td>
      <button class="btn-icon btn-primary" type="button" title="Editar" onclick="editarItem('${e.id}')">✏️</button>
      <button class="btn-icon btn-danger"  type="button" title="Excluir" onclick="removerItem('${e.id}')">🗑️</button>
    </td>
  </tr>`).join('');
  applySortHeader();
  atualizarTotais();
}

/* ===== Ajuste dinâmico do campo vendedor conforme situação ===== */

function atualizarCampoVendedor(codVendPedido, sitPedido) {
  const campoVend = document.getElementById('CodVend');
  if (!campoVend) return;

  // se for combo
  if (campoVend.tagName === 'SELECT') {
    campoVend.value = codVendPedido || '';
    campoVend.disabled = (sitPedido !== 'A'); // trava se não em aberto
  }

  // se for input readonly (vendedor fixo)
  if (campoVend.tagName === 'INPUT') {
    campoVend.value = codVendPedido || vendedorValor || '';
  }
}

/* Integração com o carregamento de pedido */
async function carregarPedido() {
  const num = parseInt(document.getElementById('NumPedido').value || '0', 10);
  if (!num) { showPopup('⚠️ Número de pedido inválido', 'error'); return; }

  try {
    const resp = await fetch(`?action=carregar_pedido&numpedido=${encodeURIComponent(num)}`);
    const d = await resp.json();

    if (d.status === 'ok') {
      setStatus(d.cabecalho.SitPedido || 'A');
      document.getElementById('DtPedido').value = d.cabecalho.DtPedido
        ? d.cabecalho.DtPedido.split('-').reverse().join('/')
        : '';

      document.getElementById('CodPessoa').value = d.cabecalho.CodPessoa || '';
      document.getElementById('NomePessoa').value = d.cliente_nome || '';

        // APLICA REGRA: BLOQUEIA CodPessoa se for um pedido carregado (num > 0)
        habilitarClientePorNumero(num);


      // Atualiza campo vendedor (mostra "CodVend - RazSocVend")
        const codVendCab = d.cabecalho.CodVend || '';
        const nomeVendCab = d.cabecalho.RazSocVend || '';
        if (vendedorFixo) {
          const campo = document.getElementById('CodVend');
          if (campo) {
            campo.value = codVendCab + (nomeVendCab ? ' - ' + nomeVendCab : '');
          }
          const hidden = document.getElementById('CodVend_hidden');
          if (hidden) hidden.value = codVendCab;
        } else {
          atualizarCampoVendedor(codVendCab, d.cabecalho.SitPedido || 'A');
        }
        const selMerc = document.getElementById('CodMerc');
        if (selMerc) {
          selMerc.value = d.cabecalho.CodMerc || '';
          habilitarMercadoPorStatus(d.cabecalho.SitPedido || 'A');
        }


        const campoMerc = document.getElementById('CodMerc');

        if (mercadoFixo) {
            if (campoMerc) campoMerc.value = d.cabecalho.CodMerc + ' - ' + (d.cabecalho.DescMerc || '');
        } else {
            if (campoMerc) {
                campoMerc.value = d.cabecalho.CodMerc || '';
                campoMerc.disabled = (d.cabecalho.SitPedido !== 'A');
            }
        }


      if (document.getElementById('CodCond'))
        document.getElementById('CodCond').value = d.cabecalho.CodCond || '';

      if (document.getElementById('TipoTitulo'))
        document.getElementById('TipoTitulo').value = d.cabecalho.TipoTitulo || '';

      if (document.getElementById('CodBanco'))
        document.getElementById('CodBanco').value = d.cabecalho.CodBanco || '';

      itensCache = d.itens.slice();
      renderItens(getSorted(itensCache));
      atualizarTotais();
      document.getElementById('totalGeral').innerText = d.totalGeral;
      
      await carregarPagamento(num); // 🔹 carrega parcelas salvas

      showPopup(`📦 Pedido ${num} carregado`);
    } else {
      showPopup('⚠️ ' + (d.msg || 'Pedido não encontrado'), 'error');
    }
  } catch (err) {
    console.error('Erro carregar pedido:', err);
    showPopup('❌ Erro ao carregar pedido', 'error');
  }
}

/* Quando iniciar novo pedido (limpar tela), restaura o comportamento padrão do vendedor */
async function novoPedido() {
  /*if (!confirm('Iniciar um novo pedido? As alterações atuais serão perdidas.')) return;*/

  await fetch('?action=limpar_itens');

  document.getElementById('NumPedido').value = '';
  setStatus('A');
  const idsLimpar = ['CodPessoa','NomePessoa','CodCond','TipoTitulo','CodBanco'];
  idsLimpar.forEach(id => { const el = document.getElementById(id); if (el) el.value = ''; });

  itensCache = [];
  renderItens(getSorted(itensCache));
  document.getElementById('totalGeral').innerText = '0,00';

  const hoje = parseSmartDate('H');
  if (hoje) {
    document.getElementById('DtPedido').value = hoje.br;
    document.getElementById('DtPedido').dataset.iso = hoje.iso;
  }

  // 🔁 Reconsulta z_usuario e atualiza o campo vendedor (fixo ou combo)
  await refreshVendedorAndApply();

    const selMerc = document.getElementById('CodMerc');
    if (selMerc) {
      selMerc.disabled = false;              // habilitado na inclusão
      selMerc.value = mercadoValor || '';    // aplica padrão se existir
    }

  // ✅ Reabilita o campo Cliente para novo pedido
  habilitarClientePorNumero(0);

  // Foca no cliente
  document.getElementById('CodPessoa').focus();
  
  atualizarTotais()
  limparPagamento();

  showPopup('🆕 Novo pedido iniciado');
}



// Mercado: aplica padrão ao abrir e habilita (inclusão)
(function initMercado(){
  const sel = document.getElementById('CodMerc');
  if (!sel) return;
  if (!sel.value && mercadoValor) {
    // seleciona a opção que corresponda ao MERCADO-PADRÃO, se existir no combo
    const opt = [...sel.options].find(o => o.value === String(mercadoValor));
    if (opt) sel.value = mercadoValor;
  }
  sel.disabled = false; // inclusão começa habilitado
})();


function removerItem(id){
  const fd=new FormData(); fd.append('id',id);
  fetch('?action=remove_item_ajax',{method:'POST',body:fd})
    .then(r=>r.json())
    .then(d=>{
      itensCache = d.itens.slice();
      renderItens(getSorted(itensCache));
      totalGeral.innerText=d.totalGeral;
      showPopup('🗑️ Removido');
    });
}

/* edição inline mantida */
function editNext(e,nextId){
  if(e.key==='Enter'||e.key==='Tab'){
    e.preventDefault();
    const nx=document.getElementById(nextId);
    if(nx){ nx.focus(); nx.select(); }
  }
}
function calcEditTotal(id){
  const q  = parseFloat(document.getElementById('eq_'+id).value)||0;
  const p  = parseFloat(document.getElementById('ep_'+id).value)||0;
  const rw = (document.getElementById('ed_'+id).value||'').trim();
  let d=0;
  if(rw.endsWith('%')){
    let perc=parseFloat(rw.replace('%','').replace(',','.'))||0;
    if(perc<0) perc=0; if(perc>100) perc=100;
    d=p*perc/100;
  }else{
    d=parseFloat(rw.replace(',','.'))||0;
    if(d<0) d=0; if(d>p) d=p;
  }
  document.getElementById('et_'+id).innerText=((p-d)*q).toLocaleString('pt-BR',{minimumFractionDigits:2});
}
function cancelEditIfAny(){
  const editing = document.querySelector('tr.editing');
  if(editing){ renderItens(getSorted(itensCache)); }
}
function editarItem(id){
  cancelEditIfAny();
  const tr=document.getElementById('linha_'+id);
  const td=tr.children;
  const ord=td[0].innerText;
  const cod=td[1].innerText;
  const des=td[2].innerText;
  const q  =parseFloat(td[3].innerText.replace(/\./g,'').replace(',','.'))||0;
  const p  =parseFloat(td[4].innerText.replace(/\./g,'').replace(',','.'))||0;
  const d  =parseFloat(td[5].innerText.replace(/\./g,'').replace(',','.'))||0;

  tr.classList.add('editing');
  tr.innerHTML=`
    <td>${ord}</td>
    <td>${cod}</td>
    <td class="descProduto">${des}</td>
    <td><input id="eq_${id}" type="number" step="0.0001" value="${q.toFixed(4)}"
               onfocus="this.select()" onkeydown="editNext(event,'ep_${id}')"></td>
    <td><input id="ep_${id}" type="number" step="0.01" value="${p.toFixed(2)}"
               onfocus="this.select()" onkeydown="editNext(event,'ed_${id}')"></td>
    <td><input id="ed_${id}" type="text" value="${d.toFixed(2)}"
               onfocus="this.select()" oninput="calcEditTotal('${id}')"
               onkeydown="editNext(event,'save_${id}')"></td>
    <td id="et_${id}">${((p-d)*q).toLocaleString('pt-BR',{minimumFractionDigits:2})}</td>
    <td>
      <button id="save_${id}" class="btn-icon btn-success" type="button" title="Salvar">✅</button>
      <button class="btn-icon btn-danger"  type="button" title="Cancelar">❌</button>
    </td>
  `;
  document.getElementById('save_'+id).onclick = ()=>salvarEdit(id);
  document.querySelector(`#linha_${id} .btn-icon.btn-danger`).onclick = ()=>renderItens(getSorted(itensCache));
  document.getElementById('save_'+id).addEventListener('keydown',(e)=>{
    if(e.key==='Enter'){ e.preventDefault(); salvarEdit(id); }
  });
  const first=document.getElementById('eq_'+id);
  first.focus(); first.select();
}
function salvarEdit(id){
  const q  = parseFloat(document.getElementById('eq_'+id).value)||0;
  const p  = parseFloat(document.getElementById('ep_'+id).value)||0;
  const rw = (document.getElementById('ed_'+id).value||'').trim();
  let d=0;
  if(rw.endsWith('%')){
    let perc=parseFloat(rw.replace('%','').replace(',','.'))||0;
    if(perc<0) perc=0; if(perc>100) perc=100;
    d=p*perc/100;
  }else{
    d=parseFloat(rw.replace(',','.'))||0;
    if(d<0) d=0; if(d>p) d=p;
  }
  const fd=new FormData();
  fd.append('id',id);
  fd.append('qty',q.toFixed(4));
  fd.append('preco',p.toFixed(2));
  fd.append('desc_vl',d.toFixed(2));
  fetch('?action=edit_item_ajax',{method:'POST',body:fd})
    .then(r=>r.json())
    .then(d=>{
      if(d.status==='ok'){
        itensCache = d.itens.slice();
        renderItens(getSorted(itensCache));
        totalGeral.innerText=d.totalGeral;
        showPopup('💾 Editado');
      }
    });
}

/* Inicializa */
setStatus('A');
if(!DtPedido.value.trim()){
  const out = parseSmartDate('H');
  if(out){ DtPedido.value=out.br; DtPedido.dataset.iso=out.iso; }
}

/* Se vendedor fixo ou mercado fixo, atualiza campos visuais no carregamento */
/* Se vendedor fixo, mostrar sempre código + nome na abertura */
if (vendedorFixo) {
  const campo = document.getElementById('CodVend');
  if (campo) {
    campo.value = vendedorValor + ' - ' + vendedorNome;
    campo.readOnly = true;
    campo.classList.add('readonly');
    // garante hidden com o código puro
    if (!document.getElementById('CodVend_hidden')) {
      const hidden = document.createElement('input');
      hidden.type = 'hidden';
      hidden.id = 'CodVend_hidden';
      hidden.value = vendedorValor;
      campo.parentNode.appendChild(hidden);
    }
  }
}

if (mercadoFixo) {
  try { document.getElementById('CodMerc').value = mercadoValor; } catch(e){}
}

renderItens(getSorted(itensCache));
// no final do script, antes do renderItens final
refreshVendedorAndApply().catch(err => console.error('refresh vendedor init:', err));


/* ============================================================
   NOVO: Controle do campo CodPessoa
   ============================================================ */
function habilitarClientePorNumero(numPedido) {
    const isNovoPedido = (parseInt(numPedido||'0', 10) === 0);
    const inputCodPessoa = document.getElementById('CodPessoa');
    // O botão de busca (TRES PONTINHOS) é o elemento irmão do input CodPessoa dentro do .codigo-container
    const btnBuscarPessoa = document.querySelector('.codigo-container button[onclick*="abrirPopupPessoa"]');

    if (inputCodPessoa) {
        inputCodPessoa.readOnly = !isNovoPedido;
        inputCodPessoa.classList.toggle('readonly', !isNovoPedido);
        // Garante que o atalho F4/Enter para busca só funciona se não estiver readonly
        inputCodPessoa.tabIndex = isNovoPedido ? 0 : -1;
    }
    if (btnBuscarPessoa) {
        btnBuscarPessoa.disabled = !isNovoPedido;
        btnBuscarPessoa.tabIndex = isNovoPedido ? 0 : -1;
    }
}

/* ============================================================
   CÁLCULO DE TOTAIS — Qtde, Desconto e Total Geral (robusto)
   - Detecta se `it.desc` é desconto unitário ou desconto total por linha
   ============================================================ */
function atualizarTotais() {
  let totalQtd = 0;
  let totalDesc = 0;
  let totalGeral = 0;

  itensCache.forEach(it => {
    const q = parseFloat(it.qty) || 0;
    const desc = parseFloat(it.desc) || 0;
    const totalLinha = parseFloat(it.total) || 0;

    totalQtd += q;
    totalDesc += desc;
    totalGeral += totalLinha;
  });

  const nf4 = v => v.toLocaleString('pt-BR', { minimumFractionDigits: 4, maximumFractionDigits: 4 });
  const nf2 = v => v.toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

  document.getElementById('totalQtd').innerText = nf4(totalQtd);
  document.getElementById('totalDesc').innerText = nf2(totalDesc);
  document.getElementById('totalGeral').innerText = nf2(totalGeral);
}


//Ao iniciar entra em modo inclusao de pedido
document.addEventListener('DOMContentLoaded', function() {
    novoPedido(); // ou a função que o botão chama diretamente
});

/* ============================================================
   PAGAMENTO — Geração e Cálculo de Parcelas (com combo funcional)
   ============================================================ */
let parcelasCache = [];
let tiposTitulo = [];

/**
 * Carrega os tipos de título disponíveis
 */
async function carregarTiposTitulo() {
  try {
    const resp = await fetch('?action=carregar_tipotitulo');
    const data = await resp.json();
    if (data.status === 'ok') {
      tiposTitulo = data.tipos;
      console.log('✔ Tipos de Título carregados:', tiposTitulo);
    } else {
      console.warn('⚠ Nenhum tipo de título retornado');
    }
  } catch (e) {
    console.error('❌ Erro ao carregar tipos de título:', e);
  }
}



/**
 * Gera as parcelas com base no total e número informado
 */
async function gerarParcelas() {
  // 🔄 Garante que os tipos estejam carregados antes de renderizar
  if (tiposTitulo.length === 0) await carregarTiposTitulo();

  const qtde = parseInt(document.getElementById('numParcelas').value) || 1;
  const intervalo = parseInt(document.getElementById('diasIntervalo').value) || 30;
  const totalPedido = parseFloat(document.getElementById('totalGeral').innerText.replace(/\./g, '').replace(',', '.')) || 0;

  if (totalPedido <= 0) {
    showPopup('⚠️ Total do pedido é zero. Não é possível gerar parcelas.', 'error');
    return;
  }

  const valorParcela = Math.round((totalPedido / qtde) * 100) / 100;
  const hoje = new Date();
  const parcelas = [];

  for (let i = 1; i <= qtde; i++) {
    const venc = new Date(hoje);
    venc.setDate(venc.getDate() + (intervalo * (i - 1)));

    parcelas.push({
      Parcela: i,
      Titulo: '',
      Sufixo: '',
      DtVenc: venc.toISOString().split('T')[0],
      ValParc: valorParcela,
      TipoTitulo: '',
      Obs: ''
    });
  }

  // Ajusta última parcela (diferença de arredondamento)
  const soma = parcelas.reduce((t, p) => t + p.ValParc, 0);
  const dif = Math.round((totalPedido - soma) * 100) / 100;
  if (Math.abs(dif) > 0.001) parcelas[parcelas.length - 1].ValParc += dif;

  parcelasCache = parcelas;
  renderParcelas();
}

/**
 * Renderiza a tabela de parcelas
 */
function renderParcelas() {
  const tb = document.getElementById('listaParcelas');
  if (!Array.isArray(parcelasCache) || !parcelasCache.length) {
    tb.innerHTML = '<tr><td colspan="6" style="text-align:center;color:#999;">Nenhuma parcela gerada.</td></tr>';
    document.getElementById('totalParcelas').innerText = '0,00';
    return;
  }

  const nf2 = v => v.toLocaleString('pt-BR', { minimumFractionDigits: 2 });

  // Monta combo de tipos de título
  const comboHTML = (tipoAtual, parcela) => `
    <select onchange="atualizarParcela(${parcela}, 'TipoTitulo', this.value)" style="width:170px;">
      <option value=""></option>
      ${tiposTitulo.map(tt => `
        <option value="${tt.TipoTitulo}" ${tt.TipoTitulo === tipoAtual ? 'selected' : ''}>
          ${tt.TipoTitulo} - ${tt.DescTipoTitulo}
        </option>
      `).join('')}
    </select>
  `;

  // Garante coerência de formato e sincronização de dados (Titulo e Sufixo sempre visíveis)
  tb.innerHTML = parcelasCache.map(p => {
    const titulo = (p.Titulo ?? '').toString().trim();
    const sufixo = (p.Sufixo ?? '').toString().trim();
    const dt = p.DtVenc ? isoParaBR(p.DtVenc) : '';
    const val = parseFloat(p.ValParc) || 0;

    return `
      <tr>
        <td>
          <input type="text"
                 value="${titulo}"
                 style="width:80px;text-align:center;"
                 onchange="atualizarParcela(${p.Parcela}, 'Titulo', this.value)">
        </td>

        <td>
          <input type="text"
                 value="${sufixo}"
                 style="width:50px;text-align:center;"
                 onchange="atualizarParcela(${p.Parcela}, 'Sufixo', this.value)">
        </td>

        <td>
          <input 
            type="text"
            value="${dt}"
            style="width:120px;text-align:center;"
            maxlength="10"
            onkeydown="if(event.key==='Enter'){event.preventDefault();this.blur();}"
            onblur="autoFormatDate(this, val => atualizarParcela(${p.Parcela}, 'DtVenc', val))"
          >
        </td>

        <td>
          <input 
            type="text"
            value="${val.toLocaleString('pt-BR',{minimumFractionDigits:2,maximumFractionDigits:2})}"
            style="width:90px;text-align:right;"
            onkeydown="if(event.key==='Enter'){this.blur();}"
            onblur="autoFormatCurrency(this, val => atualizarParcela(${p.Parcela}, 'ValParc', val))"
          >
        </td>

        <td>${comboHTML(p.TipoTitulo, p.Parcela)}</td>
        <td>
          <input type="text"
                 value="${p.Obs ?? ''}"
                 style="width:100%;"
                 onchange="atualizarParcela(${p.Parcela}, 'Obs', this.value)">
        </td>
      </tr>
    `;
  }).join('');

  // Atualiza total formatado e garante sincronização visual
  const total = parcelasCache.reduce((t, p) => t + (parseFloat(p.ValParc) || 0), 0);
  document.getElementById('totalParcelas').innerText = nf2(total);

  // Efeito visual rápido para mostrar que foi atualizado/sincronizado
  tb.parentElement.style.transition = 'background-color 0.3s';
  tb.parentElement.style.backgroundColor = '#fff9d6';
  setTimeout(() => tb.parentElement.style.backgroundColor = '', 800);
}


/**
 * Atualiza valor da parcela em cache
 */
function atualizarParcela(parcela, campo, valor) {
  const idx = parcelasCache.findIndex(p => p.Parcela === parcela);
  if (idx >= 0) {
    parcelasCache[idx][campo] = valor;
    if (campo === 'ValParc') renderParcelas();
  }
}

/**
 * Carrega os tipos assim que a página abrir
 */
window.addEventListener('DOMContentLoaded', carregarTiposTitulo);

/* ============================================================
   ZERA A SEÇÃO DE PAGAMENTO (usado ao criar novo pedido)
   ============================================================ */
function limparPagamento() {
  parcelasCache = [];
  const tb = document.getElementById('listaParcelas');
  if (tb) {
    tb.innerHTML = '<tr><td colspan="6" style="text-align:center;color:#999;">Nenhuma parcela gerada.</td></tr>';
  }
  const total = document.getElementById('totalParcelas');
  if (total) total.innerText = '0,00';
}

/* ============================================================
   CARREGA PAGAMENTO GRAVADO DO PEDIDO (pedido_parcela)
   ============================================================ */
async function carregarPagamento(numPedido) {
  if (!numPedido) return;

  try {
    const resp = await fetch(`?action=carregar_pagamento&numpedido=${numPedido}`);
    const data = await resp.json();

    if (data.status === 'ok' && data.parcelas.length > 0) {
      parcelasCache = data.parcelas.map(p => ({
        Parcela: parseInt(p.Parcela),
        Titulo: p.Titulo || '',
        Sufixo: p.Sufixo || '',
        DtVenc: p.DtVenc || '',
        ValParc: parseFloat(p.ValParc || 0),
        TipoTitulo: p.TipoTitulo || '',
        Obs: p.Obs || ''
      }));
      renderParcelas();
    } else {
      limparPagamento();
    }
  } catch (e) {
    console.error('Erro ao carregar parcelas do pedido:', e);
  }
}

/* ============================================================
   Quando o usuário altera a condição de pagamento
   ============================================================ */
async function condicaoPagamentoAlterada(codCond) {
  if (!codCond) {
    limparPagamento();
    return;
  }

  const status = (document.getElementById('Status')?.value || '').toUpperCase();

  if (status === 'A' || !status) {
    console.log('↻ Condição alterada — gerando parcelas pela condição', codCond);
    await gerarParcelasPorCondicao(codCond);
  } else {
    showPopup('⚠️ Condição só pode ser alterada com o pedido em aberto.', 'info');
  }
}

/* ============================================================
   GERAÇÃO DE PARCELAS BASEADA NA CONDIÇÃO DE PAGAMENTO
   ============================================================ */
async function gerarParcelasPorCondicao(codCond) {
  if (!codCond) return;

  // carrega tipos de título antes de renderizar
  if (tiposTitulo.length === 0) await carregarTiposTitulo();

  try {
    const resp = await fetch(`?action=carregar_condpagto&cod=${encodeURIComponent(codCond)}`);
    const data = await resp.json();

    if (data.status !== 'ok' || !data.parcelas.length) {
      showPopup('⚠️ Nenhuma regra encontrada para essa condição.', 'error');
      limparPagamento();
      return;
    }

    const totalBase = parseFloat(document.getElementById('totalGeral')
      .innerText.replace(/\./g, '').replace(',', '.')) || 0;

    if (totalBase <= 0) {
      showPopup('⚠️ Total do pedido é zero. Não é possível gerar parcelas.', 'error');
      limparPagamento();
      return;
    }

    const totalPedido = Math.round((totalBase * (data.acrescimo > 0 ? data.acrescimo : 1)) * 100) / 100;
    const hoje = new Date();
    const parcelas = [];
    let soma = 0;

    for (let i = 0; i < data.parcelas.length; i++) {
      const { prazo, percentual } = data.parcelas[i];
      const venc = new Date(hoje);

      if (data.periodo === 'M') venc.setMonth(venc.getMonth() + prazo);
      else venc.setDate(venc.getDate() + prazo);

      const val = Math.round((totalPedido * percentual / 100) * 100) / 100;
      soma += val;

      parcelas.push({
        Parcela: i + 1,
        Titulo: '',
        Sufixo: '',
        DtVenc: venc.toISOString().split('T')[0],
        ValParc: val,
        TipoTitulo: '',
        Obs: `${percentual.toFixed(2)}% - ${prazo}${data.periodo}`
      });
    }

    const dif = Math.round((totalPedido - soma) * 100) / 100;
    if (Math.abs(dif) > 0.001 && parcelas.length) {
      parcelas[parcelas.length - 1].ValParc += dif;
    }

    parcelasCache = parcelas;
    renderParcelas();

    console.log('✅ Pagamento gerado com base na condição:', data.descricao);
  } catch (e) {
    console.error('❌ Erro ao gerar parcelas pela condição:', e);
    showPopup('Erro ao gerar parcelas.', 'error');
  }
}

/* ============================================================
   Ajusta data de vencimento (formato da Data do Pedido)
   Aceita:
   - H, H+, H-, H+10, H-5
   - dd/mm/yyyy ou dd-mm-yyyy
   - yyyy-mm-dd
   ============================================================ */
function ajustarDataVencimento(input, parcelaNum) {
  let valor = (input.value || '').trim().toUpperCase();
  if (!valor) return;

  const hoje = new Date();

  // Função auxiliar para formatar yyyy-mm-dd
  const formatarISO = d => d.toISOString().split('T')[0];

  // 1️⃣ Atalhos rápidos: H, H+, H- ou H+N / H-N
  const regex = /^H([+-]\d+)?$/;
  const match = valor.match(regex);
  if (match) {
    let dias = 0;
    if (match[1]) dias = parseInt(match[1], 10);
    hoje.setDate(hoje.getDate() + dias);
    valor = formatarISO(hoje);
  }

  // 2️⃣ Data brasileira:  dd/mm/yyyy ou dd-mm-yyyy
  else if (/^\d{2}[\/-]\d{2}[\/-]\d{4}$/.test(valor)) {
    const [dia, mes, ano] = valor.split(/[\/-]/);
    valor = `${ano}-${mes.padStart(2, '0')}-${dia.padStart(2, '0')}`;
  }

  // 3️⃣ Data curta dd/mm ou dd-mm → assume o ano atual
  else if (/^\d{2}[\/-]\d{2}$/.test(valor)) {
    const [dia, mes] = valor.split(/[\/-]/);
    const ano = new Date().getFullYear();
    valor = `${ano}-${mes.padStart(2, '0')}-${dia.padStart(2, '0')}`;
  }

  // 4️⃣ yyyy/mm/dd ou yyyy-mm-dd → normaliza
  else if (/^\d{4}[\/-]\d{2}[\/-]\d{2}$/.test(valor)) {
    valor = valor.replace(/\//g, '-');
  }

  // Atualiza o campo visualmente
  input.value = valor;

  // Atualiza o array interno
  atualizarParcela(parcelaNum, 'DtVenc', valor);
}

/* ============================================================
   Função unificada de ajuste de datas
   Aceita:
   - H, H+, H-, H+N, H-N
   - dd/mm/yyyy, dd-mm-yyyy, dd/mm, dd-mm
   - yyyy-mm-dd
   Retorna e exibe sempre em formato BR (dd/mm/aaaa)
   ============================================================ */
function ajustarCampoData(input, callback) {
  let valor = (input.value || '').trim().toUpperCase();
  if (!valor) return;

  const hoje = new Date();

  // --- Funções auxiliares ---
  const formatarBR = d => {
    const dia = d.getDate().toString().padStart(2, '0');
    const mes = (d.getMonth() + 1).toString().padStart(2, '0');
    const ano = d.getFullYear();
    return `${dia}/${mes}/${ano}`;
  };
  const brParaISO = br => {
    const [d, m, y] = br.split(/[\/-]/);
    return `${y}-${m.padStart(2,'0')}-${d.padStart(2,'0')}`;
  };

  // --- Interpretação de atalhos ---
  const regex = /^H([+-]\d+)?$/;
  const match = valor.match(regex);
  if (match) {
    let dias = 0;
    if (match[1]) dias = parseInt(match[1], 10);
    hoje.setDate(hoje.getDate() + dias);
    valor = formatarBR(hoje);
  } 
  else if (/^\d{2}[\/-]\d{2}[\/-]\d{4}$/.test(valor)) {
    valor = valor.replace(/-/g, '/');
  }
  else if (/^\d{2}[\/-]\d{2}$/.test(valor)) {
    const [dia, mes] = valor.split(/[\/-]/);
    const ano = new Date().getFullYear();
    valor = `${dia}/${mes}/${ano}`;
  }
  else if (/^\d{4}[\/-]\d{2}[\/-]\d{2}$/.test(valor)) {
    const [ano, mes, dia] = valor.split(/[\/-]/);
    valor = `${dia}/${mes}/${ano}`;
  }

  // Atualiza campo com formato BR
  input.value = valor;

  // Retorna ISO para uso interno
  const valorISO = brParaISO(valor);

  // Se tiver callback, chama (ex: atualizarParcela)
  if (typeof callback === 'function') callback(valorISO);
}

// === Converte data ISO (yyyy-mm-dd) para BR (dd/mm/yyyy) com segurança ===
function isoParaBR(iso) {
  if (!iso) return ''; // se vazio, retorna vazio

  // tenta normalizar caso venha objeto Date
  if (iso instanceof Date) {
    const d = String(iso.getDate()).padStart(2, '0');
    const m = String(iso.getMonth() + 1).padStart(2, '0');
    const y = iso.getFullYear();
    return `${d}/${m}/${y}`;
  }

  // garante formato string
  iso = String(iso).trim();

  // se já estiver em formato BR, apenas retorna
  if (/^\d{2}\/\d{2}\/\d{4}$/.test(iso)) return iso;

  // se for YYYYMMDD (sem traços)
  if (/^\d{8}$/.test(iso)) {
    return `${iso.substring(6,8)}/${iso.substring(4,6)}/${iso.substring(0,4)}`;
  }

  // se for formato ISO yyyy-mm-dd
  const parts = iso.split('-');
  if (parts.length === 3) {
    const [y, m, d] = parts;
    return `${d.padStart(2,'0')}/${m.padStart(2,'0')}/${y}`;
  }

  // fallback — formato inesperado
  return iso;
}


/* ============================================================
   Formata campos numéricos no padrão moeda (0,00)
   Aceita: número puro, com vírgula ou ponto
   Exibe: 1.234,56
   ============================================================ */
function autoFormatCurrency(input, callback) {
  let valor = (input.value || '').toString().trim();

  // Remove tudo que não for número ou vírgula/ponto
  valor = valor.replace(/[^\d.,-]/g, '');

  // Troca vírgulas por pontos e converte para número
  valor = valor.replace(',', '.');
  let num = parseFloat(valor);
  if (isNaN(num)) num = 0;

  // Corrige sinal negativo (caso necessário)
  const negativo = num < 0;
  num = Math.abs(num);

  // Formata no padrão BR (duas casas)
  let valorFormatado = num.toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  if (negativo) valorFormatado = '-' + valorFormatado;

  // Atualiza o campo visualmente
  input.value = valorFormatado;

  // Retorna valor numérico “limpo” para lógica interna
  if (typeof callback === 'function') callback(num * (negativo ? -1 : 1));
}

// === Recalcula parcelas quando muda a condição de pagamento ===
document.getElementById('CodCond').addEventListener('change', async (e) => {
  const codCond = e.target.value;
  if (!codCond) return;

  // pega o total atual do pedido
  const totalStr = (document.getElementById('totalGeral')?.innerText || '0').replace(/\./g,'').replace(',','.');
  const total = parseFloat(totalStr) || 0;

  // pega a data do pedido (base para cálculo)
  const dtPedido = document.getElementById('DtPedido').value;

  try {
    const resp = await fetch(`?action=gerar_parcelas_json&codcond=${encodeURIComponent(codCond)}&total=${total}&dtpedido=${encodeURIComponent(dtPedido)}`);
    const data = await resp.json();

    if (data.status === 'ok' && Array.isArray(data.parcelas)) {
      parcelasCache = data.parcelas; // atualiza cache global
      renderParcelas(parcelasCache); // função que desenha o grid "pagamento"
      showPopup(`🧮 Parcelas recalculadas (${data.parcelas.length}) conforme condição de pagamento.`);
    } else {
      showPopup('⚠️ Erro ao gerar parcelas.','error');
      console.warn('Erro gerar parcelas:', data);
    }
  } catch (err) {
    console.error('Erro gerar parcelas:', err);
    showPopup('❌ Falha ao recalcular parcelas.','error');
  }
});


document.getElementById('CodCond').addEventListener('change', async (e) => {
  const cond = e.target.value;
  if (!cond) return;

  const totalStr = (document.getElementById('totalGeral')?.innerText || '0').replace(/\./g,'').replace(',','.');
  const total = parseFloat(totalStr) || 0;
  const dtPedido = document.getElementById('DtPedido').value;

  try {
    const resp = await fetch(`?action=gerar_parcelas_json&codcond=${encodeURIComponent(cond)}&total=${total}&dtpedido=${encodeURIComponent(dtPedido)}`);
    const data = await resp.json();

    if (data.status === 'ok') {
      parcelasCache = data.parcelas;
      renderParcelas(parcelasCache);
      showPopup(`🧮 ${data.parcelas.length} parcelas geradas conforme condição.`);
    } else {
      showPopup('⚠️ Erro ao gerar parcelas.', 'error');
    }
  } catch (err) {
    console.error(err);
    showPopup('❌ Falha ao recalcular parcelas.', 'error');
  }
});


// === Recalcula parcelas ao alterar total (mantendo CodCond atual) ===
async function recalcularParcelasAuto() {
  const cond = document.getElementById('CodCond')?.value;
  if (!cond) return;

  const totalStr = (document.getElementById('totalGeral')?.innerText || '0').replace(/\./g,'').replace(',','.');
  const total = parseFloat(totalStr) || 0;
  const dtPedido = document.getElementById('DtPedido').value || '';

  try {
    const resp = await fetch(`?action=gerar_parcelas_json&codcond=${encodeURIComponent(cond)}&total=${total}&dtpedido=${encodeURIComponent(dtPedido)}`);
    const data = await resp.json();
    if (data.status === 'ok' && Array.isArray(data.parcelas)) {
      parcelasCache = data.parcelas;
      renderParcelas();
    }
  } catch (err) {
    console.error('Erro recalcular parcelas:', err);
  }
}

</script>

</body>
</html>
