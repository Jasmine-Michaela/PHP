<?php
session_start();
require_once 'connect.php';

header('Content-Type: application/json');

$method = $_SERVER['REQUEST_METHOD'];
$response = ['success' => false, 'data' => null, 'error' => null];

try {
    switch ($method) {
        case 'GET':
            // Fetch leave requests
            $stmt = $conn->prepare("
                SELECT lr.*, e.first_name, e.last_name
                FROM leave_requests lr
                LEFT JOIN employees e ON lr.employee_id = e.employee_id
                ORDER BY lr.start_date DESC
                LIMIT 50
            ");
            $stmt->execute();
            $requests = $stmt->fetchAll(PDO::FETCH_ASSOC);
            
            // Format for API
            $formatted = [];
            foreach ($requests as $req) {
                $formatted[] = [
                    'id' => $req['leave_id'],
                    'employee' => $req['employee_name'] ?? ($req['first_name'] . ' ' . $req['last_name']),
                    'type' => $req['leave_type'],
                    'from' => $req['start_date'],
                    'to' => $req['end_date'],
                    'reason' => $req['leave_reason'],
                    'days' => $req['start_date'] && $req['end_date'] ? 
                        (new DateTime($req['start_date']))->diff(new DateTime($req['end_date']))->days + 1 : 1,
                    'status' => $req['leave_status']
                ];
            }
            
            $response['success'] = true;
            $response['data'] = $formatted;
            break;
            
        case 'POST':
            // Create new leave request
            $input = json_decode(file_get_contents('php://input'), true);
            
            if (!$input) {
                throw new Exception('Invalid input data');
            }
            
            // Get employee ID from name or use session
            $employee_id = $_SESSION['employee_id'] ?? 19;
            $employee_name = $input['employee'] ?? '';
            
            // Insert request
            $stmt = $conn->prepare("
                INSERT INTO leave_requests 
                (employee_id, employee_name, leave_type, start_date, end_date, leave_reason, leave_status)
                VALUES (?, ?, ?, ?, ?, ?, 'Pending')
            ");
            
            $result = $stmt->execute([
                $employee_id,
                $employee_name,
                $input['type'] ?? 'Vacation Leave',
                $input['from'] ?? date('Y-m-d'),
                $input['to'] ?? date('Y-m-d'),
                $input['reason'] ?? ''
            ]);
            
            if ($result) {
                $newId = $conn->lastInsertId();
                $response['success'] = true;
                $response['data'] = [
                    'id' => $newId,
                    'employee' => $employee_name,
                    'type' => $input['type'],
                    'from' => $input['from'],
                    'to' => $input['to'],
                    'reason' => $input['reason'],
                    'status' => 'Pending'
                ];
            } else {
                throw new Exception('Failed to insert record');
            }
            break;
            
        case 'PUT':
            // Update request status
            $input = json_decode(file_get_contents('php://input'), true);
            
            if (!$input || !isset($input['id']) || !isset($input['status'])) {
                throw new Exception('Missing required fields');
            }
            
            $stmt = $conn->prepare("
                UPDATE leave_requests 
                SET leave_status = ?, approved_by = ?, approval_date = CURDATE()
                WHERE leave_id = ?
            ");
            
            $result = $stmt->execute([
                $input['status'],
                $_SESSION['employee_id'] ?? 19,
                $input['id']
            ]);
            
            if ($result && $input['status'] === 'Approved') {
                // Get request details to update balance
                $detailsStmt = $conn->prepare("
                    SELECT employee_id, leave_type, start_date, end_date 
                    FROM leave_requests WHERE leave_id = ?
                ");
                $detailsStmt->execute([$input['id']]);
                $request = $detailsStmt->fetch(PDO::FETCH_ASSOC);
                
                if ($request) {
                    $start = new DateTime($request['start_date']);
                    $end = new DateTime($request['end_date']);
                    $days = $start->diff($end)->days + 1;
                    
                    $updateBalanceStmt = $conn->prepare("
                        UPDATE leave_balances 
                        SET used_credits = used_credits + ?,
                            remaining_credits = allotted_credits - (used_credits + ?)
                        WHERE employee_id = ? AND leave_type = ?
                    ");
                    $updateBalanceStmt->execute([$days, $days, $request['employee_id'], $request['leave_type']]);
                }
            }
            
            $response['success'] = true;
            $response['data'] = ['id' => $input['id'], 'status' => $input['status']];
            break;
            
        default:
            throw new Exception('Method not supported');
    }
} catch (Exception $e) {
    $response['error'] = $e->getMessage();
}

echo json_encode($response);