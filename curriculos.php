<?php
// =================================================================
// ARQUIVO DE CONFIGURAÇÃO E INICIALIZAÇÃO
// =================================================================
require_once 'config.php'; // Inclui seu arquivo de conexão com o banco
// Se estiver usando o Composer, o autoload já deve estar no config.php ou aqui.
if (file_exists(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
}

SessionManager::start();

// Proteção da página: verifica se o admin está logado
if (!SessionManager::has('admin_logged_in')) {
    header('Location: login_admin.php');
    exit;
}

// =================================================================
// PROCESSAMENTO DE AÇÕES (POST REQUESTS) - EXPORTAR CSV E EXCLUIR
// =================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Ação: Exportar para CSV
    if (isset($_POST['action']) && $_POST['action'] === 'export_csv') {
        // A lógica de exportação foi movida para um arquivo separado para organização
        // ou pode ser mantida aqui, mas é mais limpo separar.
        // Para este exemplo, a lógica de busca é refeita.
        try {
            $database = new Database();
            $pdo = $database->connect();
            
            $palavras_chave_export = isset($_POST['palavras_chave']) ? $_POST['palavras_chave'] : '';
            $params = [];
            $where_conditions = ["c.curriculo_arquivo IS NOT NULL AND c.curriculo_arquivo != ''"];

            if (!empty($palavras_chave_export)) {
                 $palavras = array_filter(array_map('trim', explode(',', mb_strtolower($palavras_chave_export, 'UTF-8'))));
                 foreach ($palavras as $kw) {
                     $where_conditions[] = "(LOWER(c.nome) LIKE ? OR LOWER(c.email) LIKE ? OR LOWER(c.experiencia) LIKE ? OR LOWER(c.pdf_text) LIKE ?)";
                     for ($i = 0; $i < 4; $i++) $params[] = "%$kw%";
                 }
            }

            $where_clause = "WHERE " . implode(" AND ", $where_conditions);
            $sql = "SELECT c.nome, c.email, c.telefone, c.escolaridade, c.experiencia FROM candidatos c $where_clause ORDER BY c.data_cadastro DESC";
            
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $candidatos = $stmt->fetchAll(PDO::FETCH_ASSOC);

            if (ob_get_level()) ob_end_clean();
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename=curriculos_filtrados_' . date('Y-m-d') . '.csv');
            $output = fopen('php://output', 'w');
            fputcsv($output, ['Nome', 'E-mail', 'Telefone', 'Escolaridade', 'Experiência']);
            foreach ($candidatos as $candidato) {
                fputcsv($output, array_values($candidato));
            }
            fclose($output);
            exit;

        } catch (Exception $e) {
            die("Erro ao exportar CSV: " . $e->getMessage());
        }
    }

    // Ação: Excluir Candidato ou Currículo (AJAX)
    if (isset($_POST['action']) && ($_POST['action'] === 'delete_candidate' || $_POST['action'] === 'delete_resume')) {
        header('Content-Type: application/json');
        $response = ['success' => false, 'message' => 'Ação inválida.'];
        $candidato_id = $_POST['candidato_id'] ?? null;

        if ($candidato_id) {
            try {
                $database = new Database();
                $pdo = $database->connect();
                
                // Primeiro, buscar o nome do arquivo do currículo para exclusão física
                $stmt = $pdo->prepare("SELECT curriculo_arquivo FROM candidatos WHERE id = ?");
                $stmt->execute([$candidato_id]);
                $candidato = $stmt->fetch(PDO::FETCH_ASSOC);
                $arquivo_curriculo = $candidato['curriculo_arquivo'] ?? null;

                if ($_POST['action'] === 'delete_candidate') {
                    // Excluir o candidato completamente
                    $stmt = $pdo->prepare("DELETE FROM candidatos WHERE id = ?");
                    $stmt->execute([$candidato_id]);
                    // Aqui você também deveria deletar candidaturas associadas
                    $stmt = $pdo->prepare("DELETE FROM candidaturas WHERE candidato_id = ?");
                    $stmt->execute([$candidato_id]);

                    $response = ['success' => true, 'message' => 'Candidato excluído com sucesso!'];
                } else { // delete_resume
                    // Apenas remove o currículo
                    $stmt = $pdo->prepare("UPDATE candidatos SET curriculo_arquivo = NULL, pdf_text = NULL WHERE id = ?");
                    $stmt->execute([$candidato_id]);
                    $response = ['success' => true, 'message' => 'Currículo removido com sucesso!'];
                }

                // Excluir o arquivo físico do servidor
                if ($arquivo_curriculo && file_exists('uploads/' . $arquivo_curriculo)) {
                    unlink('uploads/' . $arquivo_curriculo);
                }

            } catch (Exception $e) {
                $response['message'] = 'Erro no servidor: ' . $e->getMessage();
            }
        }
        echo json_encode($response);
        exit;
    }

    // Ação: Enviar e-mail ao candidato após cadastro
    if (isset($_POST['action']) && $_POST['action'] === 'send_email') {
        $candidato_email = $_POST['email'] ?? null;
        $candidato_nome = $_POST['nome'] ?? null;

        if ($candidato_email && $candidato_nome) {
            try {
                $subject = "Cadastro Realizado com Sucesso!";
                $message = "Olá $candidato_nome,\n\nObrigado por se cadastrar em nossa plataforma. Estamos felizes em tê-lo conosco!\n\nAtenciosamente,\nEquipe de Gestão de Talentos";
                $headers = "From: no-reply@empresa.com\r\n";
                $headers .= "Content-Type: text/plain; charset=UTF-8";

                if (mail($candidato_email, $subject, $message, $headers)) {
                    echo json_encode(['success' => true, 'message' => 'E-mail enviado com sucesso!']);
                } else {
                    echo json_encode(['success' => false, 'message' => 'Falha ao enviar o e-mail.']);
                }
            } catch (Exception $e) {
                echo json_encode(['success' => false, 'message' => 'Erro no servidor: ' . $e->getMessage()]);
            }
        } else {
            echo json_encode(['success' => false, 'message' => 'Dados do candidato incompletos.']);
        }
        exit;
    }

    // Ação: Upload de Currículo
    if (isset($_POST['action']) && $_POST['action'] === 'upload_resume') {
        $response = ['success' => false, 'message' => 'Erro ao fazer upload do currículo.'];

        if (isset($_FILES['curriculo']) && $_FILES['curriculo']['error'] === UPLOAD_ERR_OK) {
            $file = $_FILES['curriculo'];
            $allowed_extensions = ['pdf'];
            $max_file_size = 5 * 1024 * 1024; // 5 MB

            // Verificar extensão do arquivo
            $file_extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            if (!in_array($file_extension, $allowed_extensions)) {
                $response['message'] = 'Formato de arquivo inválido. Apenas arquivos PDF são permitidos.';
            }
            // Verificar tamanho do arquivo
            elseif ($file['size'] > $max_file_size) {
                $response['message'] = 'O arquivo excede o tamanho máximo permitido de 5 MB.';
            }
            // Validar conteúdo do arquivo (opcional)
            else {
                $upload_dir = 'uploads/';
                $new_filename = uniqid() . '.' . $file_extension;
                if (move_uploaded_file($file['tmp_name'], $upload_dir . $new_filename)) {
                    $response = ['success' => true, 'message' => 'Currículo enviado com sucesso!', 'filename' => $new_filename];
                } else {
                    $response['message'] = 'Erro ao salvar o arquivo no servidor.';
                }
            }
        } else {
            $response['message'] = 'Nenhum arquivo foi enviado ou ocorreu um erro no upload.';
        }

        echo json_encode($response);
        exit;
    }
}


// =================================================================
// FUNÇÕES AUXILIARES
// =================================================================
function removerAcentos($str) {
    return preg_replace(
        ['/[áàãâä]/u','/[éèêë]/u','/[íìîï]/u','/[óòõôö]/u','/[úùûü]/u','/[ç]/u','/[ÁÀÃÂÄ]/u','/[ÉÈÊË]/u','/[ÍÌÎÏ]/u','/[ÓÒÕÔÖ]/u','/[ÚÙÛÜ]/u','/[Ç]/u'],
        ['a','e','i','o','u','c','A','E','I','O','U','C'],
        $str
    );
}

function formatBytes($bytes) {
    if ($bytes >= 1048576) return number_format($bytes / 1048576, 2) . ' MB';
    if ($bytes >= 1024) return number_format($bytes / 1024, 2) . ' KB';
    return $bytes . ' bytes';
}

// =================================================================
// COLETA DE DADOS E FILTROS (GET REQUESTS)
// =================================================================
$candidatos = [];
$stats = ['total_curriculos' => 0, 'novos_7_dias' => 0, 'media_candidaturas' => 0];
$total_records = 0;
$total_pages = 0;
$uploads_dir = 'uploads/';

try {
    $database = new Database();
    $pdo = $database->connect();
    
    // Parâmetros de filtro e busca
    $search = trim($_GET['search'] ?? '');
    $palavras_chave_ia = trim($_GET['palavras_chave'] ?? '');
    $date_from = $_GET['date_from'] ?? '';
    $date_to = $_GET['date_to'] ?? '';
    $per_page = 15;
    $page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
    $offset = ($page - 1) * $per_page;
    
    // --- Construção da Query Principal ---
    $where_conditions = ["c.curriculo_arquivo IS NOT NULL AND c.curriculo_arquivo != ''"];
    $params = [];
    
    if (!empty($search)) {
        $where_conditions[] = "(c.nome LIKE ? OR c.email LIKE ?)";
        array_push($params, "%$search%", "%$search%");
    }
    if (!empty($date_from)) {
        $where_conditions[] = "DATE(c.data_cadastro) >= ?";
        $params[] = $date_from;
    }
    if (!empty($date_to)) {
        $where_conditions[] = "DATE(c.data_cadastro) <= ?";
        $params[] = $date_to;
    }
    
    $where_clause = "WHERE " . implode(" AND ", $where_conditions);
    
    // Contar total de registros para paginação
    $count_sql = "SELECT COUNT(*) as total FROM candidatos c $where_clause";
    $count_stmt = $pdo->prepare($count_sql);
    $count_stmt->execute($params);
    $total_records = $count_stmt->fetch(PDO::FETCH_ASSOC)['total'];
    $total_pages = ceil($total_records / $per_page);
    
    // Buscar candidatos com paginação
    $sql = "SELECT c.*, COUNT(cv.id) as total_candidaturas, MAX(cv.data_candidatura) as ultima_candidatura
            FROM candidatos c 
            LEFT JOIN candidaturas cv ON c.id = cv.candidato_id
            $where_clause
            GROUP BY c.id
            ORDER BY c.data_cadastro DESC 
            LIMIT $per_page OFFSET $offset";
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $candidatos = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // --- Coleta de Estatísticas do Dashboard ---
    $stats['total_curriculos'] = $pdo->query("SELECT COUNT(*) FROM candidatos WHERE curriculo_arquivo IS NOT NULL")->fetchColumn();
    $stats['novos_7_dias'] = $pdo->query("SELECT COUNT(*) FROM candidatos WHERE curriculo_arquivo IS NOT NULL AND data_cadastro >= DATE_SUB(NOW(), INTERVAL 7 DAY)")->fetchColumn();
    $stats['media_candidaturas'] = round($pdo->query("SELECT AVG(c.total) FROM (SELECT COUNT(id) as total FROM candidaturas GROUP BY candidato_id) as c")->fetchColumn() ?? 0, 1);
    
    // Coleta de vagas ativas com palavras-chave para a IA
    $vagas_ativas = $pdo->query("SELECT id, titulo, palavras_chave FROM vagas WHERE status = 'ativa' AND palavras_chave IS NOT NULL AND palavras_chave != ''")->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {
    // Em caso de erro, define valores padrão para evitar que a página quebre
    $candidatos = [];
    $total_records = 0;
    $total_pages = 0;
    $stats = ['total_curriculos' => 0, 'novos_7_dias' => 0, 'media_candidaturas' => 0];
    error_log("Erro no banco de dados: " . $e->getMessage());
}

// =================================================================
// LÓGICA DA INTELIGÊNCIA ARTIFICIAL (IA) APRIMORADA
// =================================================================
if (!empty($palavras_chave_ia) && count($candidatos) > 0) {
    $pdfParserDisponivel = class_exists('Smalot\\PdfParser\\Parser');
    
    $palavras_positivas = [];
    $palavras_negativas = [];

    // Separa palavras-chave positivas e negativas (iniciadas com '-')
    foreach (explode(',', $palavras_chave_ia) as $palavra) {
        $palavra = removerAcentos(mb_strtolower(trim($palavra), 'UTF-8'));
        if (strpos($palavra, '-') === 0 && strlen($palavra) > 1) {
            $palavras_negativas[] = substr($palavra, 1);
        } elseif (!empty($palavra)) {
            $palavras_positivas[] = $palavra;
        }
    }

    foreach ($candidatos as &$candidato) {
        // Extrair texto do PDF se necessário
        if ($pdfParserDisponivel && !empty($candidato['curriculo_arquivo']) && empty($candidato['pdf_text'])) {
            $pdfPath = $uploads_dir . $candidato['curriculo_arquivo'];
            if (file_exists($pdfPath)) {
                try {
                    $parser = new Smalot\PdfParser\Parser();
                    $pdf = $parser->parseFile($pdfPath);
                    $pdfText = $pdf->getText();
                    $candidato['pdf_text'] = $pdfText; // Adiciona ao array para uso imediato
                    // Salva no banco para não precisar extrair novamente
                    $updateStmt = $pdo->prepare("UPDATE candidatos SET pdf_text = ? WHERE id = ?");
                    $updateStmt->execute([$pdfText, $candidato['id']]);
                } catch (Exception $e) { /* Ignora erros de parsing */ }
            }
        }

        // Verifica se o texto do currículo está vazio ou "bagunçado"
        if (empty($candidato['pdf_text']) || preg_match('/[^a-zA-Z0-9\s.,;!?]/', $candidato['pdf_text'])) {
            $candidato['match_score'] = 0; // Zera a pontuação
            $candidato['palavras_encontradas'] = [];
            $candidato['vagas_sugeridas'] = [];
            continue; // Pula para o próximo candidato
        }

        // Verifica se o texto do currículo segue estrutura básica (exemplo simplificado)
        $secoes_esperadas = ['resumo', 'experiência profissional', 'formação acadêmica'];
        $texto_normalizado = removerAcentos(mb_strtolower($candidato['pdf_text'], 'UTF-8'));
        $estrutura_valida = true;

        foreach ($secoes_esperadas as $secao) {
            if (strpos($texto_normalizado, $secao) === false) {
                $estrutura_valida = false;
                break;
            }
        }

        if (!$estrutura_valida) {
            $candidato['match_score'] = 0; // Zera a pontuação
            $candidato['palavras_encontradas'] = [];
            $candidato['vagas_sugeridas'] = [];
            continue; // Pula para o próximo candidato
        }

        // Monta o conteúdo completo do candidato para análise
        $conteudo_candidato = implode(' ', [
            $candidato['nome'], $candidato['email'], $candidato['experiencia'], 
            $candidato['escolaridade'], $candidato['pdf_text']
        ]);
        $conteudo_normalizado = removerAcentos(mb_strtolower($conteudo_candidato, 'UTF-8'));

        // --- Cálculo de Pontuação (Score) ---
        $score = 0;
        $palavras_encontradas = [];
        $tem_palavra_negativa = false;

        // 1. Verifica palavras negativas
        foreach ($palavras_negativas as $kw) {
            if (strpos($conteudo_normalizado, $kw) !== false) {
                $tem_palavra_negativa = true;
                break;
            }
        }

        // Se encontrou palavra negativa, zera o score e pula para o próximo
        if ($tem_palavra_negativa) {
            $candidato['match_score'] = -1; // Marca como desqualificado
            $candidato['palavras_encontradas'] = [];
            $candidato['vagas_sugeridas'] = [];
            continue;
        }

        // 2. Calcula score com palavras positivas
        foreach ($palavras_positivas as $kw) {
            if (strpos($conteudo_normalizado, $kw) !== false) {
                $score++;
                $palavras_encontradas[] = $kw;
                // Adiciona peso extra se a palavra estiver na experiência
                if (strpos(removerAcentos(mb_strtolower($candidato['experiencia'], 'UTF-8')), $kw) !== false) {
                    $score += 1.5;
                }
            }
        }
        
        // 3. Bônus por engajamento
        if ($candidato['total_candidaturas'] > 2) $score += 1;
        if (!empty($candidato['ultima_candidatura']) && strtotime($candidato['ultima_candidatura']) > strtotime('-30 days')) $score += 0.5;

        // 4. Penalidade por rejeições
        $rejeicoes = $candidato['total_rejeicoes'] ?? 0; // Supondo que o total de rejeições esteja disponível
        if ($rejeicoes > 0) {
            $score -= min($rejeicoes * 0.5, 3); // Reduz 0.5 por rejeição, até um máximo de 3 pontos
        }

        $candidato['match_score'] = $score;
        $candidato['palavras_encontradas'] = array_unique($palavras_encontradas);
        
        // --- IA: Sugestão de Vagas ---
        $vagas_sugeridas = [];
        if ($score > 0) { // Só sugere se o candidato tiver algum match inicial
            foreach ($vagas_ativas as $vaga) {
                $palavras_vaga = array_filter(array_map('trim', explode(',', mb_strtolower($vaga['palavras_chave'], 'UTF-8'))));
                if (empty($palavras_vaga)) continue;

                $matches_vaga = 0;
                foreach ($palavras_vaga as $kw_vaga) {
                    if (strpos($conteudo_normalizado, removerAcentos($kw_vaga)) !== false) {
                        $matches_vaga++;
                    }
                }
                $compatibilidade = round(($matches_vaga / count($palavras_vaga)) * 100);
                if ($compatibilidade >= 50) { // Limiar de 50% de compatibilidade
                    $vagas_sugeridas[] = ['titulo' => $vaga['titulo'], 'compatibilidade' => $compatibilidade];
                }
            }
            // Ordena as sugestões pela maior compatibilidade
            usort($vagas_sugeridas, fn($a, $b) => $b['compatibilidade'] <=> $a['compatibilidade']);
        }
        $candidato['vagas_sugeridas'] = $vagas_sugeridas;
    }
    unset($candidato); // Importante para quebrar a referência do loop

    // Ordena a lista final de candidatos pelo score
    usort($candidatos, fn($a, $b) => ($b['match_score'] ?? -1) <=> ($a['match_score'] ?? -1));
}
?>
<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0"/>
    <title>Central de Currículos Inteligente | Gestão de Talentos</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet" />
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root {
            --primary-color: #2a5298;
            --secondary-color: #1e3c72;
            --accent-color: #3b82f6;
            --success-color: #10b981;
            --danger-color: #ef4444;
            --warning-color: #f59e0b;
            --bg-light: #f8f9fa;
            --bg-white: #ffffff;
            --text-dark: #1e293b;
            --text-light: #64748b;
            --border-color: #e5e7eb;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: 'Inter', sans-serif;
            background-color: var(--bg-light);
            color: var(--text-dark);
        }
        .container { max-width: 1600px; margin: 0 auto; padding: 20px; }
        /* Header */
        header {
            background: linear-gradient(135deg, var(--secondary-color), var(--primary-color));
            padding: 1rem 2rem; color: white;
            box-shadow: 0 4px B20px rgba(0, 0, 0, 0.1);
            display: flex; justify-content: space-between; align-items: center;
        }
        .logo-section { display: flex; align-items: center; gap: 15px; }
        .logo-section h2 { font-size: 1.5rem; }
        .back-btn {
            background: rgba(255, 255, 255, 0.1); color: white; padding: 12px 24px;
            border-radius: 10px; text-decoration: none; transition: all 0.3s ease;
            font-weight: 500; border: 1px solid rgba(255, 255, 255, 0.2);
        }
        .back-btn:hover { background: rgba(255, 255, 255, 0.2); transform: translateY(-2px); }
        /* Page Title */
        .page-title {
            background: var(--bg-white); padding: 40px; border-radius: 20px;
            box-shadow: 0 10px 40px rgba(0, 0, 0, 0.08); margin-bottom: 30px;
            text-align: center; border: 1px solid var(--border-color);
        }
        .page-title h1 { color: var(--secondary-color); margin-bottom: 15px; font-size: 2.2rem; }
        .page-title p { color: var(--text-light); font-size: 1.1rem; }
        /* Stats Section */
        .stats-section {
            display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
            gap: 25px; margin-bottom: 40px;
        }
        .stat-card {
            background: var(--bg-white); padding: 30px; border-radius: 16px;
            box-shadow: 0 8px 30px rgba(0, 0, 0, 0.08); transition: all 0.3s ease;
            position: relative; overflow: hidden; border-top: 4px solid var(--accent-color);
        }
        .stat-card:hover { transform: translateY(-8px); box-shadow: 0 20px 50px rgba(0, 0, 0, 0.12); }
        .stat-header { display: flex; align-items: center; justify-content: space-between; margin-bottom: 15px; }
        .stat-icon {
            width: 50px; height: 50px; border-radius: 12px; display: flex; align-items: center; justify-content: center;
            font-size: 1.5rem; color: white; background: var(--accent-color);
        }
        .stat-number { font-size: 2.5rem; font-weight: 700; color: var(--text-dark); margin-bottom: 5px; }
        .stat-label { color: var(--text-light); font-weight: 500; }
        /* Filtros e Ações */
        .filters-section {
            background: var(--bg-white); padding: 30px; border-radius: 16px;
            box-shadow: 0 8px 30px rgba(0, 0, 0, 0.08); margin-bottom: 30px;
        }
        .filters-title {
            display: flex; align-items: center; gap: 12px; margin-bottom: 20px;
            color: var(--text-dark); font-size: 1.3rem; font-weight: 600;
        }
        .filters-form { display: flex; flex-wrap: wrap; gap: 20px; align-items: flex-end; }
        .filter-group { display: flex; flex-direction: column; gap: 8px; flex-grow: 1; }
        .filter-label { font-weight: 600; color: var(--text-dark); font-size: 0.9rem; }
        .filter-input {
            padding: 12px 16px; border: 1px solid var(--border-color); border-radius: 10px;
            font-size: 1rem; transition: all 0.3s ease; background: var(--bg-light);
        }
        .filter-input:focus { outline: none; border-color: var(--accent-color); box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.1); }
        .btn {
            padding: 12px 24px; border: none; border-radius: 10px; cursor: pointer;
            font-weight: 600; transition: all 0.3s ease; display: inline-flex;
            align-items: center; justify-content: center; gap: 8px; text-decoration: none;
        }
        .btn-primary { background: var(--accent-color); color: white; }
        .btn-primary:hover { background: #2563eb; transform: translateY(-2px); box-shadow: 0 4px 15px rgba(59, 130, 246, 0.3); }
        .btn-secondary { background: var(--border-color); color: var(--text-dark); }
        .btn-secondary:hover { background: #d1d5db; }
        .btn-success { background: var(--success-color); color: white; }
        .btn-success:hover { background: #059669; transform: translateY(-2px); box-shadow: 0 4px 15px rgba(16, 185, 129, 0.3); }
        
        /* Tabela de Currículos */
        .results-section { background: var(--bg-white); border-radius: 16px; box-shadow: 0 8px 30px rgba(0, 0, 0, 0.08); overflow: hidden; }
        .curriculos-table { width: 100%; border-collapse: collapse; }
        .curriculos-table th, .curriculos-table td { padding: 18px 20px; text-align: left; border-bottom: 1px solid var(--border-color); }
        .curriculos-table th { background: var(--bg-light); font-weight: 600; color: var(--text-light); font-size: 0.8rem; text-transform: uppercase; letter-spacing: 0.5px; }
        .curriculos-table tbody tr:hover { background: #fdfdfe; }
        
        .candidato-info-cell { display: flex; align-items: center; gap: 15px; }
        .candidato-avatar {
            width: 45px; height: 45px; background: var(--accent-color); border-radius: 50%;
            display: flex; align-items: center; justify-content: center; color: white;
            font-weight: 600; font-size: 1.1rem; flex-shrink: 0;
        }
        .candidato-details h4 { font-weight: 600; color: var(--text-dark); margin-bottom: 4px; }
        .candidato-details span { color: var(--text-light); font-size: 0.9rem; }
        .action-buttons { display: flex; gap: 8px; flex-wrap: wrap; }
        .btn-sm { padding: 6px 12px; font-size: 0.85rem; border-radius: 6px; }
        .btn-view { background: #e0f2fe; color: #0284c7; }
        .btn-download { background: #dcfce7; color: #16a34a; }
        .btn-delete { background: #fee2e2; color: #dc2626; }

        /* Estilos IA */
        .ia-results { margin-top: 8px; padding: 8px; background: #f0f5ff; border-radius: 8px; font-size: 0.85rem; }
        .ia-score { font-weight: bold; }
        .ia-score.high { color: #166534; }
        .ia-score.medium { color: #b45309; }
        .ia-score.low { color: #991b1b; }
        .ia-score.rejected { color: #7f1d1d; background: #fee2e2; padding: 2px 6px; border-radius: 4px;}
        .ia-keywords, .ia-suggestions { margin-top: 5px; color: #4b5563; }
        .ia-suggestions ul { padding-left: 18px; margin-top: 5px; }
        .compat-badge { font-weight: bold; padding: 2px 6px; border-radius: 4px; color: white; }
        .compat-high { background-color: var(--success-color); }
        .compat-medium { background-color: var(--warning-color); }

        /* Modal */
        .modal-overlay {
            position: fixed; top: 0; left: 0; width: 100%; height: 100%;
            background: rgba(0, 0, 0, 0.6); display: none; align-items: center;
            justify-content: center; z-index: 1000;
        }
        .modal-content {
            background: white; padding: 30px; border-radius: 16px;
            box-shadow: 0 10px 30px rgba(0, 0, 0, 0.2); max-width: 500px;
            text-align: center;
        }
        .modal-content h3 { margin-bottom: 10px; font-size: 1.5rem; color: var(--text-dark); }
        .modal-content p { margin-bottom: 25px; color: var(--text-light); }
        .modal-actions { display: flex; justify-content: center; gap: 15px; }
        
        /* Empty State */
        .empty-state { text-align: center; padding: 80px 20px; color: var(--text-light); }
        .empty-state i { font-size: 4rem; margin-bottom: 20px; opacity: 0.3; }

        /* Loader */
        .loader {
            border: 4px solid #f3f3f3; border-radius: 50%; border-top: 4px solid var(--accent-color);
            width: 30px; height: 30px; animation: spin 1s linear infinite;
            margin: 20px auto;
        }
        @keyframes spin { 0% { transform: rotate(0deg); } 100% { transform: rotate(360deg); } }
    </style>
</head>
<body>

    <header>
        <div class="logo-section">
            <i class="fas fa-brain fa-2x"></i>
            <h2>Central de Currículos Inteligente</h2>
        </div>
        <a href="admin.php" class="back-btn">
            <i class="fas fa-arrow-left"></i> Voltar ao Painel
        </a>
    </header>

    <div class="container">
        <div class="page-title">
            <h1><i class="fas fa-folder-open"></i> Gestão e Triagem de Talentos</h1>
            <p>Utilize a IA para encontrar os melhores candidatos e otimizar seu processo seletivo.</p>
        </div>

        <!-- Dashboard de Estatísticas -->
        <div class="stats-section">
            <div class="stat-card">
                <div class="stat-header"><div class="stat-icon"><i class="fas fa-file-pdf"></i></div></div>
                <div class="stat-number"><?= $stats['total_curriculos'] ?></div>
                <div class="stat-label">Total de Currículos</div>
            </div>
            <div class="stat-card">
                <div class="stat-header"><div class="stat-icon" style="background:var(--success-color);"><i class="fas fa-user-plus"></i></div></div>
                <div class="stat-number"><?= $stats['novos_7_dias'] ?></div>
                <div class="stat-label">Novos na Última Semana</div>
            </div>
            <div class="stat-card">
                <div class="stat-header"><div class="stat-icon" style="background:var(--warning-color);"><i class="fas fa-chart-line"></i></div></div>
                <div class="stat-number"><?= $stats['media_candidaturas'] ?></div>
                <div class="stat-label">Média de Candidaturas/Perfil</div>
            </div>
            <div class="stat-card">
                 <div class="stat-header"><div class="stat-icon" style="background:var(--danger-color);"><i class="fas fa-hdd"></i></div></div>
                <?php
                    $total_size = 0;
                    if (is_dir($uploads_dir)) {
                        $files = glob($uploads_dir . '*.pdf');
                        foreach ($files as $file) {
                            $total_size += filesize($file);
                        }
                    }
                ?>
                <div class="stat-number"><?= formatBytes($total_size) ?></div>
                <div class="stat-label">Espaço Utilizado</div>
            </div>
        </div>

        <!-- Seção de Filtros -->
        <div class="filters-section">
            <div class="filters-title"><i class="fas fa-filter"></i> Filtros e Análise IA</div>
            <form method="GET" action="">
                <div class="filters-form">
                    <div class="filter-group">
                        <label for="search" class="filter-label">Buscar Candidato</label>
                        <input type="text" id="search" name="search" class="filter-input" placeholder="Nome ou e-mail..." value="<?= htmlspecialchars($search) ?>">
                    </div>
                    <div class="filter-group" style="flex-grow: 2;">
                        <label for="palavras_chave" class="filter-label">Análise por IA</label>
                        <input type="text" id="palavras_chave" name="palavras_chave" class="filter-input" placeholder="Ex: php, liderança, -junior" value="<?= htmlspecialchars($palavras_chave_ia) ?>">
                    </div>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-search"></i> Filtrar</button>
                    <a href="curriculos.php#results" class="btn btn-secondary"><i class="fas fa-eraser"></i> Limpar</a>
                    <button type="button" id="exportBtn" class="btn btn-success"><i class="fas fa-file-csv"></i> Exportar</button>
                </div>
                 <small style="display: block; margin-top: 10px; color: var(--text-light);">
                    <b>Dica de IA:</b> Use vírgulas para separar palavras-chave. Use um hífen (ex: <b>-operador</b>) para excluir candidatos com uma palavra específica.
                </small>
            </form>
            <form id="exportForm" method="POST" style="display: none;">
                <input type="hidden" name="action" value="export_csv">
                <input type="hidden" name="palavras_chave" value="<?= htmlspecialchars($palavras_chave_ia) ?>">
            </form>
        </div>

        <!-- Tabela de Resultados -->
        <div id="results" class="results-section">
            <?php if (empty($candidatos)): ?>
                <div class="empty-state">
                    <i class="fas fa-users-slash"></i>
                    <h3>Nenhum candidato encontrado</h3>
                    <p>Tente ajustar seus filtros ou aguarde novos cadastros.</p>
                </div>
            <?php else: ?>
                <table class="curriculos-table">
                    <thead>
                        <tr>
                            <th>Candidato & Análise IA</th>
                            <th>Arquivo / Data de Envio</th>
                            <th>Ações</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($candidatos as $candidato): ?>
                        <tr>
                            <td>
                                <div class="candidato-info-cell">
                                    <div class="candidato-avatar">
                                        <?= strtoupper(substr($candidato['nome'], 0, 1)) ?>
                                    </div>
                                    <div class="candidato-details">
                                        <h4><?= htmlspecialchars($candidato['nome']) ?></h4>
                                        <span><?= htmlspecialchars($candidato['email']) ?></span>

                                        <?php if (isset($candidato['match_score'])): ?>
                                        <div class="ia-results">
                                            <?php if ($candidato['match_score'] == -1): ?>
                                                <span class="ia-score rejected"><i class="fas fa-times-circle"></i> Desqualificado por palavra-chave negativa</span>
                                            <?php else: 
                                                $score = $candidato['match_score'];
                                                $score_class = 'low';
                                                if ($score >= 5) $score_class = 'high';
                                                elseif ($score >= 2) $score_class = 'medium';
                                            ?>
                                                <span class="ia-score <?= $score_class ?>"><i class="fas fa-cogs"></i> Pontuação IA: <?= $score ?></span>
                                                <?php if (!empty($candidato['palavras_encontradas'])): ?>
                                                    <div class="ia-keywords"><b>Palavras-chave:</b> <?= implode(', ', $candidato['palavras_encontradas']) ?></div>
                                                <?php endif; ?>
                                                <?php if (!empty($candidato['vagas_sugeridas'])): ?>
                                                <div class="ia-suggestions">
                                                    <b><i class="fas fa-lightbulb"></i> Vagas Sugeridas:</b>
                                                    <ul>
                                                        <?php foreach(array_slice($candidato['vagas_sugeridas'], 0, 2) as $sugestao): 
                                                            $compat_class = 'medium';
                                                            if ($sugestao['compatibilidade'] >= 75) $compat_class = 'high';
                                                        ?>
                                                        <li>
                                                            <?= htmlspecialchars($sugestao['titulo']) ?> 
                                                            <span class="compat-badge compat-<?= $compat_class ?>"><?= $sugestao['compatibilidade'] ?>%</span>
                                                        </li>
                                                        <?php endforeach; ?>
                                                    </ul>
                                                </div>
                                                <?php endif; ?>
                                            <?php endif; ?>
                                        </div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </td>
                            <td>
                                <div><i class="fas fa-file-pdf"></i> <?= htmlspecialchars($candidato['curriculo_arquivo']) ?></div>
                                <small style="color:var(--text-light)"><?= date('d/m/Y H:i', strtotime($candidato['data_cadastro'])) ?></small>
                            </td>
                            <td>
                                <div class="action-buttons">
                                    <?php if (file_exists($uploads_dir . $candidato['curriculo_arquivo'])): ?>
                                    <a href="<?= $uploads_dir . $candidato['curriculo_arquivo'] ?>" target="_blank" class="btn btn-sm btn-view"><i class="fas fa-eye"></i></a>
                                    <a href="<?= $uploads_dir . $candidato['curriculo_arquivo'] ?>" download class="btn btn-sm btn-download"><i class="fas fa-download"></i></a>
                                    <?php endif; ?>
                                    <button onclick="openDeleteModal(<?= $candidato['id'] ?>, '<?= addslashes($candidato['nome']) ?>', 'delete_resume')" class="btn btn-sm btn-delete" title="Excluir apenas o currículo"><i class="fas fa-file-excel"></i></button>
                                    <button onclick="openDeleteModal(<?= $candidato['id'] ?>, '<?= addslashes($candidato['nome']) ?>', 'delete_candidate')" class="btn btn-sm btn-delete" title="Excluir candidato completo"><i class="fas fa-user-times"></i></button>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        
        <!-- TODO: Paginação, se houver muitos resultados -->

    </div>

    <!-- Modal de Confirmação -->
    <div id="deleteModal" class="modal-overlay">
        <div class="modal-content">
            <h3 id="modalTitle">Confirmar Exclusão</h3>
            <p id="modalText">Você tem certeza que deseja realizar esta ação? Ela não pode ser desfeita.</p>
            <div class="modal-actions">
                <button id="modalCancelBtn" class="btn btn-secondary">Cancelar</button>
                <button id="modalConfirmBtn" class="btn btn-danger"><i class="fas fa-trash"></i> Confirmar</button>
            </div>
        </div>
    </div>
    
    <script>
    document.addEventListener('DOMContentLoaded', function() {
        const modal = document.getElementById('deleteModal');
        const modalCancelBtn = document.getElementById('modalCancelBtn');
        const modalConfirmBtn = document.getElementById('modalConfirmBtn');
        const exportBtn = document.getElementById('exportBtn');
        const exportForm = document.getElementById('exportForm');

        // Lógica do Modal de Exclusão
        let deletePayload = {};

        window.openDeleteModal = function(id, name, action) {
            deletePayload = { candidato_id: id, action: action };
            const modalTitle = document.getElementById('modalTitle');
            const modalText = document.getElementById('modalText');
            
            if (action === 'delete_candidate') {
                modalTitle.innerHTML = `<i class="fas fa-user-times"></i> Excluir Candidato?`;
                modalText.textContent = `Você está prestes a excluir permanentemente o candidato "${name}" e todos os seus dados. Esta ação não pode ser desfeita.`;
            } else {
                modalTitle.innerHTML = `<i class="fas fa-file-excel"></i> Excluir Currículo?`;
                modalText.textContent = `Você está prestes a excluir apenas o arquivo de currículo de "${name}". O cadastro do candidato será mantido.`;
            }
            
            modal.style.display = 'flex';
        }

        function closeModal() {
            modal.style.display = 'none';
        }

        modalCancelBtn.addEventListener('click', closeModal);
        modal.addEventListener('click', function(e) {
            if (e.target === modal) closeModal();
        });

        modalConfirmBtn.addEventListener('click', function() {
            const btn = this;
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Processando...';

            fetch(window.location.href, {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: new URLSearchParams(deletePayload)
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    // Remover a linha da tabela sem recarregar a página
                    const row = document.querySelector(`tr[data-candidato-id='${deletePayload.candidato_id}']`);
                    if(row) row.remove();
                    // Poderia mostrar uma notificação de sucesso aqui
                } else {
                    alert('Erro: ' + data.message);
                }
            })
            .catch(error => alert('Ocorreu um erro de comunicação.'))
            .finally(() => {
                btn.disabled = false;
                btn.innerHTML = '<i class="fas fa-trash"></i> Confirmar';
                closeModal();
                // Recarrega a página para garantir consistência dos dados
                setTimeout(() => window.location.reload(), 500);
            });
        });

        // Lógica de Exportação
        if(exportBtn) {
            exportBtn.addEventListener('click', function() {
                exportForm.submit();
            });
        }

    });
    </script>
</body>
</html>
