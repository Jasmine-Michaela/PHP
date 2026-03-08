<?php
session_start();
require_once 'connect.php';

// Get employee ID from session or use default (19)
$current_employee_id = $_SESSION['employee_id'] ?? 19;

try {
    // Get leave statistics for dashboard
    $stmt = $conn->prepare("
        SELECT 
            COUNT(*) as total_requests,
            SUM(CASE WHEN leave_status = 'Pending' THEN 1 ELSE 0 END) as pending_count,
            SUM(CASE WHEN leave_status = 'Approved' THEN 1 ELSE 0 END) as approved_count,
            SUM(CASE WHEN leave_status = 'Rejected' THEN 1 ELSE 0 END) as rejected_count
        FROM leave_requests
    ");
    $stmt->execute();
    $leaveStats = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$leaveStats) {
        $leaveStats = [
            'total_requests' => 0,
            'pending_count' => 0,
            'approved_count' => 0,
            'rejected_count' => 0
        ];
    }
    
    // Get pending leave requests for approval view
    $stmt = $conn->prepare("
        SELECT lr.*, e.first_name, e.last_name, e.department_id, d.department_name
        FROM leave_requests lr
        LEFT JOIN employees e ON lr.employee_id = e.employee_id
        LEFT JOIN departments d ON e.department_id = d.department_id
        WHERE lr.leave_status = 'Pending'
        ORDER BY lr.start_date ASC
    ");
    $stmt->execute();
    $pendingRequests = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Get leave balances for all employees
    $stmt = $conn->prepare("
        SELECT lb.*, e.first_name, e.last_name
        FROM leave_balances lb
        JOIN employees e ON lb.employee_id = e.employee_id
        ORDER BY e.last_name, e.first_name
    ");
    $stmt->execute();
    $leaveBalances = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Get recent leave requests for history
    $stmt = $conn->prepare("
        SELECT lr.*, e.first_name, e.last_name
        FROM leave_requests lr
        LEFT JOIN employees e ON lr.employee_id = e.employee_id
        ORDER BY lr.start_date DESC
        LIMIT 20
    ");
    $stmt->execute();
    $recentRequests = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Monthly report data
    $stmt = $conn->prepare("
        SELECT 
            DATE_FORMAT(start_date, '%Y-%m') as month,
            leave_type,
            COUNT(*) as request_count,
            SUM(DATEDIFF(end_date, start_date) + 1) as total_days
        FROM leave_requests
        WHERE start_date >= DATE_SUB(CURDATE(), INTERVAL 6 MONTH)
        GROUP BY DATE_FORMAT(start_date, '%Y-%m'), leave_type
        ORDER BY month DESC, leave_type
    ");
    $stmt->execute();
    $reportData = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
} catch(PDOException $e) {
    error_log("Leave Management data error: " . $e->getMessage());
    $leaveStats = [
        'total_requests' => 0,
        'pending_count' => 0,
        'approved_count' => 0,
        'rejected_count' => 0
    ];
    $pendingRequests = [];
    $leaveBalances = [];
    $recentRequests = [];
    $reportData = [];
}

// Get employee list for dropdowns
try {
    $stmt = $conn->query("
        SELECT employee_id, first_name, last_name 
        FROM employees 
        WHERE profile_status = 'Active'
        ORDER BY last_name, first_name
    ");
    $employees = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch(PDOException $e) {
    $employees = [];
}

// Handle form submissions
$message = '';
$messageType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['action'])) {
        switch ($_POST['action']) {
            case 'create_request':
                try {
                    $start_date = $_POST['start_date'];
                    $end_date = $_POST['end_date'];
                    
                    if (strtotime($end_date) < strtotime($start_date)) {
                        throw new Exception("End date cannot be before start date");
                    }
                    
                    $employee_id = $_POST['employee_id'];
                    
                    // Get employee name
                    $empStmt = $conn->prepare("SELECT first_name, last_name FROM employees WHERE employee_id = ?");
                    $empStmt->execute([$employee_id]);
                    $emp = $empStmt->fetch(PDO::FETCH_ASSOC);
                    $employee_name = $emp ? $emp['first_name'] . ' ' . $emp['last_name'] : 'Unknown Employee';
                    
                    $stmt = $conn->prepare("
                        INSERT INTO leave_requests 
                        (employee_id, employee_name, leave_type, start_date, end_date, leave_reason, leave_status)
                        VALUES (?, ?, ?, ?, ?, ?, 'Pending')
                    ");
                    
                    $result = $stmt->execute([
                        $employee_id,
                        $employee_name,
                        $_POST['leave_type'],
                        $start_date,
                        $end_date,
                        $_POST['leave_reason']
                    ]);
                    
                    if ($result) {
                        $message = "Leave request submitted successfully!";
                        $messageType = "success";
                        header("Location: " . $_SERVER['PHP_SELF'] . "?success=1&tab=request");
                        exit();
                    } else {
                        throw new Exception("Failed to insert record");
                    }
                    
                } catch(Exception $e) {
                    $message = "Error submitting request: " . $e->getMessage();
                    $messageType = "danger";
                }
                break;
                
            case 'update_status':
                if (isset($_POST['leave_id'], $_POST['status'])) {
                    try {
                        // Check if leave request exists
                        $checkStmt = $conn->prepare("SELECT leave_id FROM leave_requests WHERE leave_id = ?");
                        $checkStmt->execute([$_POST['leave_id']]);
                        
                        if ($checkStmt->rowCount() == 0) {
                            throw new Exception("Leave request not found");
                        }
                        
                        // Update the leave request
                        $stmt = $conn->prepare("
                            UPDATE leave_requests 
                            SET leave_status = ?, 
                                approved_by = ?, 
                                approval_date = CURDATE()
                            WHERE leave_id = ?
                        ");
                        
                        $result = $stmt->execute([
                            $_POST['status'], 
                            $current_employee_id, 
                            $_POST['leave_id']
                        ]);
                        
                        if ($result) {
                            // If approved, update leave balance
                            if ($_POST['status'] === 'Approved') {
                                // Get leave request details
                                $detailsStmt = $conn->prepare("
                                    SELECT employee_id, leave_type, start_date, end_date 
                                    FROM leave_requests WHERE leave_id = ?
                                ");
                                $detailsStmt->execute([$_POST['leave_id']]);
                                $request = $detailsStmt->fetch(PDO::FETCH_ASSOC);
                                
                                if ($request) {
                                    // Calculate days
                                    $start = new DateTime($request['start_date']);
                                    $end = new DateTime($request['end_date']);
                                    $days = $start->diff($end)->days + 1;
                                    
                                    // Update leave balance
                                    $updateBalanceStmt = $conn->prepare("
                                        UPDATE leave_balances 
                                        SET used_credits = used_credits + ?,
                                            remaining_credits = allotted_credits - (used_credits + ?)
                                        WHERE employee_id = ? AND leave_type = ?
                                    ");
                                    $updateBalanceStmt->execute([$days, $days, $request['employee_id'], $request['leave_type']]);
                                }
                            }
                            
                            $message = "Leave request " . strtolower($_POST['status']) . " successfully!";
                            $messageType = "success";
                            header("Location: " . $_SERVER['PHP_SELF'] . "?success=1&status=" . $_POST['status'] . "&tab=approval");
                            exit();
                        } else {
                            throw new Exception("Failed to update status");
                        }
                        
                    } catch(Exception $e) {
                        $message = "Error updating status: " . $e->getMessage();
                        $messageType = "danger";
                    }
                }
                break;
                
            case 'update_balance':
                if (isset($_POST['balance_id'], $_POST['used_credits'])) {
                    try {
                        $stmt = $conn->prepare("
                            UPDATE leave_balances 
                            SET used_credits = ?,
                                remaining_credits = allotted_credits - ?
                            WHERE balance_id = ?
                        ");
                        $result = $stmt->execute([
                            $_POST['used_credits'],
                            $_POST['used_credits'],
                            $_POST['balance_id']
                        ]);
                        
                        if ($result) {
                            $message = "Leave balance updated successfully!";
                            $messageType = "success";
                            header("Location: " . $_SERVER['PHP_SELF'] . "?success=1&tab=balance");
                            exit();
                        }
                    } catch(Exception $e) {
                        $message = "Error updating balance: " . $e->getMessage();
                        $messageType = "danger";
                    }
                }
                break;
        }
    }
}

// Check for success message from redirect
if (isset($_GET['success']) && $_GET['success'] == 1) {
    $status = isset($_GET['status']) ? $_GET['status'] : 'updated';
    $message = "Leave request $status successfully!";
    $messageType = "success";
}

// Get active tab from URL
$active_tab = isset($_GET['tab']) ? $_GET['tab'] : 'dashboard';

// Leave policies
$leavePolicies = [
    ['type' => 'Vacation Leave', 'days_per_year' => 15, 'max_consecutive' => 10, 'notice_required' => '7 days'],
    ['type' => 'Sick Leave', 'days_per_year' => 15, 'max_consecutive' => 5, 'notice_required' => 'Same day'],
    ['type' => 'Emergency Leave', 'days_per_year' => 3, 'max_consecutive' => 3, 'notice_required' => 'As soon as possible'],
    ['type' => 'Maternity Leave', 'days_per_year' => 60, 'max_consecutive' => 60, 'notice_required' => '30 days'],
    ['type' => 'Paternity Leave', 'days_per_year' => 7, 'max_consecutive' => 7, 'notice_required' => '7 days'],
    ['type' => 'Bereavement Leave', 'days_per_year' => 3, 'max_consecutive' => 3, 'notice_required' => '1 day']
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Leave Management System</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap5.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css">

    <link rel="stylesheet" href="../assets/css/style-hr1.css">
    <link rel="stylesheet" href="../assets/css/modules/leave-management/leave-management.css">
    
    <style>
        .leave-stat-card {
            transition: transform 0.2s;
        }
        .leave-stat-card:hover {
            transform: translateY(-5px);
        }
        .status-badge {
            font-size: 0.85rem;
            padding: 0.35rem 0.65rem;
        }
        .dataTables_wrapper {
            padding: 1rem 0;
        }
        .action-buttons form {
            display: inline-block;
        }
        .workflow-badge {
            font-size: 0.75rem;
            padding: 0.25rem 0.5rem;
        }
    </style>
</head>
<body>
    <main class="container py-4 py-md-5">
        <?php if ($message): ?>
            <div class="alert alert-<?php echo $messageType; ?> alert-dismissible fade show" role="alert">
                <?php echo htmlspecialchars($message); ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <div class="lm-wrap">
            <section class="lm-header p-4 p-md-5 shadow-sm mb-4">
                <div class="d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-3">
                    <div>
                        <h1 class="h3 mb-2"><i class="fas fa-calendar-check me-2"></i>Leave Management</h1>
                        <p class="mb-0 opacity-75">Manage leave dashboard, requests, approvals, balances, and reports in one page.</p>
                    </div>
                    <a href="../dashboardhr3.php" class="btn btn-light" id="backToDashboardLink">
                        <i class="fas fa-arrow-left me-2"></i>Back to Dashboard
                    </a>
                </div>
            </section>

            <section class="card border-0 shadow-sm mb-4">
                <div class="card-body">
                    <div class="lm-subnav d-flex flex-wrap gap-2" role="tablist" aria-label="Leave Management submodules">
                        <button type="button" class="btn btn-outline-primary <?php echo $active_tab == 'dashboard' ? 'active' : ''; ?>" data-bs-toggle="tab" data-bs-target="#dashboard" data-submodule="Leave Dashboard">Leave Dashboard</button>
                        <button type="button" class="btn btn-outline-primary <?php echo $active_tab == 'request' ? 'active' : ''; ?>" data-bs-toggle="tab" data-bs-target="#request" data-submodule="Leave Request">Leave Request</button>
                        <button type="button" class="btn btn-outline-primary <?php echo $active_tab == 'approval' ? 'active' : ''; ?>" data-bs-toggle="tab" data-bs-target="#approval" data-submodule="Leave Approval">Leave Approval</button>
                        <button type="button" class="btn btn-outline-primary <?php echo $active_tab == 'balance' ? 'active' : ''; ?>" data-bs-toggle="tab" data-bs-target="#balance" data-submodule="Leave Balance">Leave Balance</button>
                        <button type="button" class="btn btn-outline-primary <?php echo $active_tab == 'policy' ? 'active' : ''; ?>" data-bs-toggle="tab" data-bs-target="#policy" data-submodule="Leave Policy">Leave Policy</button>
                        <button type="button" class="btn btn-outline-primary <?php echo $active_tab == 'reports' ? 'active' : ''; ?>" data-bs-toggle="tab" data-bs-target="#reports" data-submodule="Leave Reports">Leave Reports</button>
                    </div>
                </div>
            </section>

            <section class="card border-0 shadow-sm">
                <div class="card-body">
                    <div class="tab-content" id="leaveManagementTabs">
                        <!-- Leave Dashboard Tab -->
                        <div class="tab-pane fade <?php echo $active_tab == 'dashboard' ? 'show active' : ''; ?>" id="dashboard" role="tabpanel">
                            <h4 class="mb-4">Leave Dashboard</h4>
                            
                            <!-- Statistics Cards -->
                            <div class="row g-4 mb-4">
                                <div class="col-md-3">
                                    <div class="card border-0 shadow-sm leave-stat-card bg-primary text-white">
                                        <div class="card-body">
                                            <div class="d-flex justify-content-between align-items-center">
                                                <div>
                                                    <h6 class="text-white-50 mb-2">Total Requests</h6>
                                                    <h3 class="mb-0"><?php echo $leaveStats['total_requests'] ?? 0; ?></h3>
                                                </div>
                                                <i class="fas fa-calendar-check fa-3x opacity-50"></i>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div class="col-md-3">
                                    <div class="card border-0 shadow-sm leave-stat-card bg-warning text-white">
                                        <div class="card-body">
                                            <div class="d-flex justify-content-between align-items-center">
                                                <div>
                                                    <h6 class="text-white-50 mb-2">Pending</h6>
                                                    <h3 class="mb-0"><?php echo $leaveStats['pending_count'] ?? 0; ?></h3>
                                                </div>
                                                <i class="fas fa-hourglass-half fa-3x opacity-50"></i>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div class="col-md-3">
                                    <div class="card border-0 shadow-sm leave-stat-card bg-success text-white">
                                        <div class="card-body">
                                            <div class="d-flex justify-content-between align-items-center">
                                                <div>
                                                    <h6 class="text-white-50 mb-2">Approved</h6>
                                                    <h3 class="mb-0"><?php echo $leaveStats['approved_count'] ?? 0; ?></h3>
                                                </div>
                                                <i class="fas fa-check-circle fa-3x opacity-50"></i>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div class="col-md-3">
                                    <div class="card border-0 shadow-sm leave-stat-card bg-danger text-white">
                                        <div class="card-body">
                                            <div class="d-flex justify-content-between align-items-center">
                                                <div>
                                                    <h6 class="text-white-50 mb-2">Rejected</h6>
                                                    <h3 class="mb-0"><?php echo $leaveStats['rejected_count'] ?? 0; ?></h3>
                                                </div>
                                                <i class="fas fa-times-circle fa-3x opacity-50"></i>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Recent Requests Table -->
                            <div class="card border-0 shadow-sm">
                                <div class="card-header bg-transparent">
                                    <h5 class="mb-0">Recent Leave Requests</h5>
                                </div>
                                <div class="table-responsive">
                                    <table class="table table-hover align-middle mb-0">
                                        <thead>
                                            <tr>
                                                <th>Employee</th>
                                                <th>Leave Type</th>
                                                <th>Start Date</th>
                                                <th>End Date</th>
                                                <th>Status</th>
                                                <th>Reason</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php if (!empty($recentRequests)): ?>
                                                <?php foreach ($recentRequests as $request): ?>
                                                <tr>
                                                    <td><?php echo htmlspecialchars(($request['first_name'] ?? '') . ' ' . ($request['last_name'] ?? '')); ?></td>
                                                    <td><?php echo htmlspecialchars($request['leave_type'] ?? ''); ?></td>
                                                    <td><?php echo !empty($request['start_date']) ? date('M d, Y', strtotime($request['start_date'])) : 'N/A'; ?></td>
                                                    <td><?php echo !empty($request['end_date']) ? date('M d, Y', strtotime($request['end_date'])) : 'N/A'; ?></td>
                                                    <td>
                                                        <span class="badge bg-<?php 
                                                            echo $request['leave_status'] == 'Approved' ? 'success' : 
                                                                ($request['leave_status'] == 'Pending' ? 'warning' : 'danger'); 
                                                        ?> status-badge">
                                                            <?php echo $request['leave_status'] ?? 'Unknown'; ?>
                                                        </span>
                                                    </td>
                                                    <td><?php echo htmlspecialchars(substr($request['leave_reason'] ?? '', 0, 30)) . '...'; ?></td>
                                                </tr>
                                                <?php endforeach; ?>
                                            <?php else: ?>
                                                <tr>
                                                    <td colspan="6" class="text-center text-muted py-3">No recent leave requests found</td>
                                                </tr>
                                            <?php endif; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>

                        <!-- Leave Request Tab -->
                        <div class="tab-pane fade <?php echo $active_tab == 'request' ? 'show active' : ''; ?>" id="request" role="tabpanel">
                            <h4 class="mb-4">New Leave Request</h4>
                            
                            <form method="POST" action="" class="needs-validation" novalidate>
                                <input type="hidden" name="action" value="create_request">
                                
                                <div class="row g-3">
                                    <div class="col-md-6">
                                        <label for="employee_id" class="form-label">Employee *</label>
                                        <select class="form-select" id="employee_id" name="employee_id" required>
                                            <option value="">Select Employee</option>
                                            <?php foreach ($employees as $emp): ?>
                                            <option value="<?php echo $emp['employee_id']; ?>">
                                                <?php echo htmlspecialchars($emp['first_name'] . ' ' . $emp['last_name']); ?>
                                            </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    
                                    <div class="col-md-6">
                                        <label for="employee_name" class="form-label">Employee Name (Display)</label>
                                        <input type="text" class="form-control" id="employee_name" name="employee_name" 
                                               placeholder="Will auto-fill if employee selected" readonly>
                                    </div>
                                    
                                    <div class="col-md-6">
                                        <label for="leave_type" class="form-label">Leave Type *</label>
                                        <select class="form-select" id="leave_type" name="leave_type" required>
                                            <option value="">Select Leave Type</option>
                                            <option value="Vacation Leave">Vacation Leave</option>
                                            <option value="Sick Leave">Sick Leave</option>
                                            <option value="Emergency Leave">Emergency Leave</option>
                                            <option value="Maternity Leave">Maternity Leave</option>
                                            <option value="Paternity Leave">Paternity Leave</option>
                                            <option value="Bereavement Leave">Bereavement Leave</option>
                                        </select>
                                    </div>
                                    
                                    <div class="col-md-3">
                                        <label for="start_date" class="form-label">Start Date *</label>
                                        <input type="date" class="form-control" id="start_date" name="start_date" 
                                               min="<?php echo date('Y-m-d'); ?>" required>
                                    </div>
                                    
                                    <div class="col-md-3">
                                        <label for="end_date" class="form-label">End Date *</label>
                                        <input type="date" class="form-control" id="end_date" name="end_date" 
                                               min="<?php echo date('Y-m-d'); ?>" required>
                                    </div>
                                    
                                    <div class="col-12">
                                        <label for="leave_reason" class="form-label">Reason for Leave *</label>
                                        <textarea class="form-control" id="leave_reason" name="leave_reason" 
                                                  rows="3" required></textarea>
                                    </div>
                                    
                                    <div class="col-12">
                                        <button type="submit" class="btn btn-primary">
                                            <i class="fas fa-paper-plane me-2"></i>Submit Request
                                        </button>
                                        <button type="reset" class="btn btn-secondary">
                                            <i class="fas fa-undo me-2"></i>Reset
                                        </button>
                                    </div>
                                </div>
                            </form>
                        </div>

                        <!-- Leave Approval Tab -->
                        <div class="tab-pane fade <?php echo $active_tab == 'approval' ? 'show active' : ''; ?>" id="approval" role="tabpanel">
                            <h4 class="mb-4">Pending Leave Approvals</h4>
                            
                            <?php if (empty($pendingRequests)): ?>
                                <div class="alert alert-info">
                                    <i class="fas fa-info-circle me-2"></i>No pending leave requests to approve.
                                </div>
                            <?php else: ?>
                                <div class="table-responsive">
                                    <table class="table table-hover align-middle" id="approvalTable">
                                        <thead>
                                            <tr>
                                                <th>Employee</th>
                                                <th>Department</th>
                                                <th>Leave Type</th>
                                                <th>Start Date</th>
                                                <th>End Date</th>
                                                <th>Days</th>
                                                <th>Reason</th>
                                                <th>Actions</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($pendingRequests as $request): 
                                                $days = 1;
                                                if (!empty($request['start_date']) && !empty($request['end_date'])) {
                                                    $start = new DateTime($request['start_date']);
                                                    $end = new DateTime($request['end_date']);
                                                    $days = $start->diff($end)->days + 1;
                                                }
                                                
                                                $employeeName = '';
                                                if (!empty($request['first_name']) && !empty($request['last_name'])) {
                                                    $employeeName = $request['first_name'] . ' ' . $request['last_name'];
                                                } else {
                                                    $employeeName = $request['employee_name'] ?? 'Unknown Employee';
                                                }
                                            ?>
                                            <tr>
                                                <td><?php echo htmlspecialchars($employeeName); ?></td>
                                                <td><?php echo htmlspecialchars($request['department_name'] ?? 'N/A'); ?></td>
                                                <td><?php echo htmlspecialchars($request['leave_type'] ?? 'N/A'); ?></td>
                                                <td><?php echo !empty($request['start_date']) ? date('M d, Y', strtotime($request['start_date'])) : 'N/A'; ?></td>
                                                <td><?php echo !empty($request['end_date']) ? date('M d, Y', strtotime($request['end_date'])) : 'N/A'; ?></td>
                                                <td><?php echo $days; ?></td>
                                                <td><?php echo htmlspecialchars(substr($request['leave_reason'] ?? '', 0, 30)); ?></td>
                                                <td class="action-buttons">
                                                    <form method="POST" action="" class="d-inline" onsubmit="return confirm('Are you sure you want to approve this leave request?')">
                                                        <input type="hidden" name="action" value="update_status">
                                                        <input type="hidden" name="leave_id" value="<?php echo $request['leave_id']; ?>">
                                                        <input type="hidden" name="status" value="Approved">
                                                        <button type="submit" class="btn btn-sm btn-success" title="Approve">
                                                            <i class="fas fa-check"></i>
                                                        </button>
                                                    </form>
                                                    <form method="POST" action="" class="d-inline" onsubmit="return confirm('Are you sure you want to reject this leave request?')">
                                                        <input type="hidden" name="action" value="update_status">
                                                        <input type="hidden" name="leave_id" value="<?php echo $request['leave_id']; ?>">
                                                        <input type="hidden" name="status" value="Rejected">
                                                        <button type="submit" class="btn btn-sm btn-danger" title="Reject">
                                                            <i class="fas fa-times"></i>
                                                        </button>
                                                    </form>
                                                    <button type="button" class="btn btn-sm btn-info" title="View Details" 
                                                            onclick='viewDetails(<?php echo json_encode($request); ?>)'>
                                                        <i class="fas fa-eye"></i>
                                                    </button>
                                                </td>
                                            </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endif; ?>
                        </div>

                        <!-- Leave Balance Tab -->
                        <div class="tab-pane fade <?php echo $active_tab == 'balance' ? 'show active' : ''; ?>" id="balance" role="tabpanel">
                            <h4 class="mb-4">Employee Leave Balances</h4>
                            
                            <?php if (empty($leaveBalances)): ?>
                                <div class="alert alert-info">
                                    <i class="fas fa-info-circle me-2"></i>No leave balance records found.
                                </div>
                            <?php else: ?>
                                <div class="table-responsive">
                                    <table class="table table-hover align-middle" id="balanceTable">
                                        <thead>
                                            <tr>
                                                <th>Employee</th>
                                                <th>Leave Type</th>
                                                <th>Allotted</th>
                                                <th>Used</th>
                                                <th>Remaining</th>
                                                <th>Utilization</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($leaveBalances as $balance): 
                                                $percentage = ($balance['allotted_credits'] > 0) 
                                                    ? ($balance['used_credits'] / $balance['allotted_credits']) * 100 
                                                    : 0;
                                            ?>
                                            <tr>
                                                <td><?php echo htmlspecialchars(($balance['first_name'] ?? '') . ' ' . ($balance['last_name'] ?? '')); ?></td>
                                                <td><?php echo htmlspecialchars($balance['leave_type'] ?? ''); ?></td>
                                                <td><?php echo htmlspecialchars($balance['allotted_credits'] ?? 0); ?></td>
                                                <td><?php echo htmlspecialchars($balance['used_credits'] ?? 0); ?></td>
                                                <td>
                                                    <span class="badge bg-<?php echo ($balance['remaining_credits'] ?? 0) > 5 ? 'success' : 'warning'; ?>">
                                                        <?php echo htmlspecialchars($balance['remaining_credits'] ?? 0); ?>
                                                    </span>
                                                </td>
                                                <td style="width: 200px;">
                                                    <div class="progress" style="height: 20px;">
                                                        <div class="progress-bar bg-<?php 
                                                            echo $percentage >= 80 ? 'danger' : ($percentage >= 50 ? 'warning' : 'success'); 
                                                        ?>" role="progressbar" 
                                                             style="width: <?php echo $percentage; ?>%"
                                                             aria-valuenow="<?php echo $percentage; ?>" 
                                                             aria-valuemin="0" 
                                                             aria-valuemax="100">
                                                            <?php echo round($percentage); ?>%
                                                        </div>
                                                    </div>
                                                </td>
                                            </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endif; ?>
                        </div>

                        <!-- Leave Policy Tab -->
                        <div class="tab-pane fade <?php echo $active_tab == 'policy' ? 'show active' : ''; ?>" id="policy" role="tabpanel">
                            <h4 class="mb-4">Leave Policies</h4>
                            
                            <div class="row g-4">
                                <?php foreach ($leavePolicies as $policy): ?>
                                <div class="col-md-4">
                                    <div class="card border-0 shadow-sm h-100">
                                        <div class="card-body">
                                            <h5 class="card-title"><?php echo $policy['type']; ?></h5>
                                            <ul class="list-unstyled mt-3">
                                                <li class="mb-2">
                                                    <i class="fas fa-calendar-alt text-primary me-2"></i>
                                                    <strong>Days/Year:</strong> <?php echo $policy['days_per_year']; ?>
                                                </li>
                                                <li class="mb-2">
                                                    <i class="fas fa-clock text-primary me-2"></i>
                                                    <strong>Max Consecutive:</strong> <?php echo $policy['max_consecutive']; ?> days
                                                </li>
                                                <li class="mb-2">
                                                    <i class="fas fa-bell text-primary me-2"></i>
                                                    <strong>Notice Required:</strong> <?php echo $policy['notice_required']; ?>
                                                </li>
                                            </ul>
                                        </div>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        </div>

                        <!-- Leave Reports Tab -->
                        <div class="tab-pane fade <?php echo $active_tab == 'reports' ? 'show active' : ''; ?>" id="reports" role="tabpanel">
                            <h4 class="mb-4">Leave Reports</h4>
                            
                            <!-- Summary Cards -->
                            <div class="row g-4 mb-4">
                                <div class="col-md-4">
                                    <div class="card border-0 shadow-sm">
                                        <div class="card-body">
                                            <h6 class="text-muted mb-2">Average Leave Days/Employee</h6>
                                            <h3>8.5</h3>
                                            <small class="text-success">↑ 12% from last month</small>
                                        </div>
                                    </div>
                                </div>
                                <div class="col-md-4">
                                    <div class="card border-0 shadow-sm">
                                        <div class="card-body">
                                            <h6 class="text-muted mb-2">Most Used Leave Type</h6>
                                            <h3>Vacation</h3>
                                            <small>45% of all leaves</small>
                                        </div>
                                    </div>
                                </div>
                                <div class="col-md-4">
                                    <div class="card border-0 shadow-sm">
                                        <div class="card-body">
                                            <h6 class="text-muted mb-2">Peak Leave Month</h6>
                                            <h3>December</h3>
                                            <small>32 requests last year</small>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Monthly Report Table -->
                            <div class="card border-0 shadow-sm">
                                <div class="card-header bg-transparent d-flex justify-content-between align-items-center">
                                    <h5 class="mb-0">Monthly Leave Summary</h5>
                                    <button class="btn btn-sm btn-primary" onclick="exportReport()">
                                        <i class="fas fa-download me-2"></i>Export Report
                                    </button>
                                </div>
                                <div class="table-responsive">
                                    <table class="table table-hover align-middle mb-0">
                                        <thead>
                                            <tr>
                                                <th>Month</th>
                                                <th>Leave Type</th>
                                                <th>Number of Requests</th>
                                                <th>Total Days</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php if (!empty($reportData)): ?>
                                                <?php foreach ($reportData as $report): ?>
                                                <tr>
                                                    <td><?php echo date('F Y', strtotime($report['month'] . '-01')); ?></td>
                                                    <td><?php echo htmlspecialchars($report['leave_type']); ?></td>
                                                    <td><?php echo $report['request_count']; ?></td>
                                                    <td><?php echo $report['total_days']; ?> days</td>
                                                </tr>
                                                <?php endforeach; ?>
                                            <?php else: ?>
                                                <tr>
                                                    <td colspan="4" class="text-center text-muted py-3">No report data available</td>
                                                </tr>
                                            <?php endif; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </section>
        </div>
    </main>

    <!-- View Details Modal -->
    <div class="modal fade" id="detailsModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Leave Request Details</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body" id="detailsModalBody">
                    <!-- Details will be populated here -->
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    
    <script>
        // Initialize DataTables
        $(document).ready(function() {
            if ($.fn.DataTable) {
                $('#approvalTable').DataTable({
                    pageLength: 10,
                    responsive: true,
                    language: {
                        search: "_INPUT_",
                        searchPlaceholder: "Search..."
                    }
                });
                
                $('#balanceTable').DataTable({
                    pageLength: 10,
                    responsive: true,
                    language: {
                        search: "_INPUT_",
                        searchPlaceholder: "Search..."
                    }
                });
            }
        });

        // Auto-fill employee name
        document.getElementById('employee_id')?.addEventListener('change', function() {
            const selected = this.options[this.selectedIndex];
            const nameInput = document.getElementById('employee_name');
            if (selected && selected.value) {
                nameInput.value = selected.text;
            } else {
                nameInput.value = '';
            }
        });

        // Form validation
        (function() {
            'use strict';
            var forms = document.querySelectorAll('.needs-validation');
            Array.prototype.slice.call(forms).forEach(function(form) {
                form.addEventListener('submit', function(event) {
                    if (!form.checkValidity()) {
                        event.preventDefault();
                        event.stopPropagation();
                    }
                    form.classList.add('was-validated');
                }, false);
            });
        })();

        // Date validation
        document.getElementById('start_date')?.addEventListener('change', function() {
            const endDate = document.getElementById('end_date');
            endDate.min = this.value;
            if (endDate.value && endDate.value < this.value) {
                endDate.value = this.value;
            }
        });

        // Tab persistence
        document.querySelectorAll('[data-bs-toggle="tab"]').forEach(button => {
            button.addEventListener('shown.bs.tab', function(event) {
                const targetId = event.target.getAttribute('data-bs-target').replace('#', '');
                localStorage.setItem('activeLeaveTab', targetId);
                
                const url = new URL(window.location);
                url.searchParams.set('tab', targetId);
                window.history.replaceState({}, '', url);
            });
        });

        // Restore active tab
        const urlParams = new URLSearchParams(window.location.search);
        const urlTab = urlParams.get('tab');
        
        if (urlTab) {
            const tab = document.querySelector(`[data-bs-target="#${urlTab}"]`);
            if (tab) {
                new bootstrap.Tab(tab).show();
            }
        } else {
            const activeTab = localStorage.getItem('activeLeaveTab');
            if (activeTab) {
                const tab = document.querySelector(`[data-bs-target="#${activeTab}"]`);
                if (tab) {
                    new bootstrap.Tab(tab).show();
                }
            }
        }

        // View details
        function viewDetails(request) {
            const modalBody = document.getElementById('detailsModalBody');
            
            let days = 1;
            if (request.start_date && request.end_date) {
                const start = new Date(request.start_date);
                const end = new Date(request.end_date);
                const diffTime = Math.abs(end - start);
                days = Math.ceil(diffTime / (1000 * 60 * 60 * 24)) + 1;
            }
            
            const employeeName = request.first_name && request.last_name 
                ? request.first_name + ' ' + request.last_name 
                : (request.employee_name || 'Unknown Employee');
            
            modalBody.innerHTML = `
                <table class="table table-bordered">
                    <tr>
                        <th style="width: 40%">Employee:</th>
                        <td>${employeeName}</td>
                    </tr>
                    <tr>
                        <th>Department:</th>
                        <td>${request.department_name || 'N/A'}</td>
                    </tr>
                    <tr>
                        <th>Leave Type:</th>
                        <td>${request.leave_type || 'N/A'}</td>
                    </tr>
                    <tr>
                        <th>Start Date:</th>
                        <td>${request.start_date ? new Date(request.start_date).toLocaleDateString() : 'N/A'}</td>
                    </tr>
                    <tr>
                        <th>End Date:</th>
                        <td>${request.end_date ? new Date(request.end_date).toLocaleDateString() : 'N/A'}</td>
                    </tr>
                    <tr>
                        <th>Number of Days:</th>
                        <td>${days}</td>
                    </tr>
                    <tr>
                        <th>Reason:</th>
                        <td>${request.leave_reason || 'No reason provided'}</td>
                    </tr>
                    <tr>
                        <th>Status:</th>
                        <td><span class="badge bg-warning">${request.leave_status || 'Pending'}</span></td>
                    </tr>
                </table>
            `;
            
            new bootstrap.Modal(document.getElementById('detailsModal')).show();
        }

        // Export report
        function exportReport() {
            const table = document.querySelector('#reports table');
            if (!table) {
                Swal.fire({
                    icon: 'error',
                    title: 'Error',
                    text: 'No data to export!',
                    timer: 2000,
                    showConfirmButton: false
                });
                return;
            }
            
            let csv = [];
            
            const headers = [];
            table.querySelectorAll('thead th').forEach(th => {
                headers.push(th.textContent);
            });
            csv.push(headers.join(','));
            
            table.querySelectorAll('tbody tr').forEach(tr => {
                const row = [];
                tr.querySelectorAll('td').forEach(td => {
                    row.push('"' + td.textContent.replace(/"/g, '""') + '"');
                });
                csv.push(row.join(','));
            });
            
            const blob = new Blob([csv.join('\n')], { type: 'text/csv' });
            const url = window.URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = 'leave_report_' + new Date().toISOString().slice(0,10) + '.csv';
            a.click();
            
            Swal.fire({
                icon: 'success',
                title: 'Report Exported',
                text: 'Your report has been downloaded successfully!',
                timer: 2000,
                showConfirmButton: false
            });
        }
    </script>
    
    <script src="../assets/js/modules/leave-management/leave-management.js"></script>
    <script src="../assets/js/module-back-link.js"></script>
</body>
</html>