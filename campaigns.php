<?php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

require_once '../config/database.php';
require_once '../includes/auth_check.php';

class Campaigns {
    private $conn;
    private $accountId;
    
    public function __construct($accountId) {
        $db = Database::getInstance();
        $this->conn = $db->getConnection();
        $this->accountId = $accountId;
    }
    
    // Get target audience
    public function getAudience($target = 'expired', $search = '', $referral = '') {
        try {
            $today = date('Y-m-d');
            $query = "";
            $params = [];
            
            if ($target === 'active') {
                $query = "
                    SELECT DISTINCT c.* 
                    FROM clients c
                    JOIN subscriptions s ON c.id = s.client_id
                    WHERE c.account_id = ? 
                    AND s.end_date >= ? 
                    AND s.status = 'active'
                    AND c.phone IS NOT NULL AND c.phone != ''
                ";
                $params = [$this->accountId, $today];
                
            } elseif ($target === 'expired') {
                $query = "
                    SELECT c.* 
                    FROM clients c
                    WHERE c.account_id = ?
                    AND c.phone IS NOT NULL AND c.phone != ''
                    AND c.id NOT IN (
                        SELECT client_id FROM subscriptions 
                        WHERE end_date >= ? AND status = 'active'
                    )
                ";
                $params = [$this->accountId, $today];
                
            } else { // all
                $query = "
                    SELECT * FROM clients 
                    WHERE account_id = ? 
                    AND phone IS NOT NULL AND phone != ''
                ";
                $params = [$this->accountId];
            }
            
            // Add search filter
            if ($search) {
                $query .= " AND (c.first_name LIKE ? OR c.last_name LIKE ? OR c.phone LIKE ?)";
                $searchParam = "%$search%";
                $params[] = $searchParam;
                $params[] = $searchParam;
                $params[] = $searchParam;
            }
            
            // Add referral filter
            if ($referral) {
                $query .= " AND c.referrals LIKE ?";
                $params[] = "%$referral%";
            }
            
            $query .= " ORDER BY c.first_name, c.last_name";
            
            $stmt = $this->conn->prepare($query);
            $stmt->execute($params);
            $audience = $stmt->fetchAll();
            
            // Decode referrals
            foreach ($audience as &$client) {
                $client['referrals'] = json_decode($client['referrals'] ?? '[]', true);
            }
            
            return [
                'success' => true,
                'data' => $audience,
                'count' => count($audience)
            ];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    // Create campaign
    public function createCampaign($data) {
        try {
            $this->conn->beginTransaction();
            
            // Get audience
            $audienceResult = $this->getAudience(
                $data['target_audience'], 
                $data['search'] ?? '', 
                $data['referral'] ?? ''
            );
            
            if (!$audienceResult['success']) {
                throw new Exception($audienceResult['message']);
            }
            
            $audience = $audienceResult['data'];
            if (empty($audience)) {
                throw new Exception('No recipients found for the selected criteria');
            }
            
            // Create campaign
            $stmt = $this->conn->prepare("
                INSERT INTO campaigns 
                (account_id, target_audience, message, country_code, recipients_count) 
                VALUES (?, ?, ?, ?, ?)
            ");
            
            $stmt->execute([
                $this->accountId,
                $data['target_audience'],
                $data['message'],
                $data['country_code'] ?? '961',
                count($audience)
            ]);
            
            $campaignId = $this->conn->lastInsertId();
            
            // Add recipients
            foreach ($audience as $client) {
                $stmt = $this->conn->prepare("
                    INSERT INTO campaign_recipients (campaign_id, client_id) 
                    VALUES (?, ?)
                ");
                $stmt->execute([$campaignId, $client['id']]);
            }
            
            $this->conn->commit();
            
            // Generate WhatsApp links
            $links = [];
            foreach ($audience as $client) {
                $phone = preg_replace('/[^0-9]/', '', $client['phone']);
                if (strlen($phone) < 7) continue;
                
                // Add country code if not present
                if (!str_starts_with($phone, $data['country_code'])) {
                    $phone = $data['country_code'] . $phone;
                }
                
                $links[] = [
                    'client_id' => $client['id'],
                    'name' => $client['first_name'] . ' ' . $client['last_name'],
                    'phone' => $phone,
                    'url' => 'https://wa.me/' . $phone . '?text=' . urlencode($data['message'])
                ];
            }
            
            return [
                'success' => true,
                'message' => 'Campaign created successfully',
                'campaign_id' => $campaignId,
                'recipients' => $links
            ];
        } catch (Exception $e) {
            $this->conn->rollBack();
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    // Get campaign history
    public function getHistory($limit = 10) {
        try {
            $stmt = $this->conn->prepare("
                SELECT c.*, 
                    (SELECT COUNT(*) FROM campaign_recipients cr 
                     WHERE cr.campaign_id = c.id AND cr.is_sent = 1) as sent_count
                FROM campaigns c
                WHERE c.account_id = ?
                ORDER BY c.created_at DESC
                LIMIT ?
            ");
            $stmt->execute([$this->accountId, $limit]);
            $campaigns = $stmt->fetchAll();
            
            return ['success' => true, 'data' => $campaigns];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    // Mark recipient as sent
    public function markSent($campaignId, $clientId) {
        try {
            $stmt = $this->conn->prepare("
                UPDATE campaign_recipients 
                SET is_sent = 1, sent_at = NOW() 
                WHERE campaign_id = ? AND client_id = ?
            ");
            $stmt->execute([$campaignId, $clientId]);
            
            return ['success' => true, 'message' => 'Marked as sent'];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
}

// Check authentication
$authCheck = checkAuth();
if (!$authCheck['success']) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

// Handle API requests
$campaigns = new Campaigns($authCheck['account_id']);
$action = $_GET['action'] ?? '';

switch ($action) {
    case 'get_audience':
        $target = $_GET['target'] ?? 'expired';
        $search = $_GET['search'] ?? '';
        $referral = $_GET['referral'] ?? '';
        echo json_encode($campaigns->getAudience($target, $search, $referral));
        break;
        
    case 'create':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            echo json_encode(['success' => false, 'message' => 'Method not allowed']);
            break;
        }
        $data = json_decode(file_get_contents('php://input'), true);
        echo json_encode($campaigns->createCampaign($data));
        break;
        
    case 'history':
        $limit = $_GET['limit'] ?? 10;
        echo json_encode($campaigns->getHistory($limit));
        break;
        
    case 'mark_sent':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            echo json_encode(['success' => false, 'message' => 'Method not allowed']);
            break;
        }
        $data = json_decode(file_get_contents('php://input'), true);
        echo json_encode($campaigns->markSent($data['campaign_id'], $data['client_id']));
        break;
        
    default:
        echo json_encode(['success' => false, 'message' => 'Invalid action']);
}
?>
