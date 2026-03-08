window.HRSubmodules = window.HRSubmodules || {};

(function (registry) {
    'use strict';

    // Simple workflow state management using localStorage
    const WORKFLOW_KEY = 'hospitalHrLeaveWorkflow';

    function safeJsonParse(raw, fallback) {
        if (!raw) return fallback;
        try {
            const parsed = JSON.parse(raw);
            return parsed && typeof parsed === 'object' ? parsed : fallback;
        } catch (_err) {
            return fallback;
        }
    }

    function getWorkflowMap() {
        return safeJsonParse(localStorage.getItem(WORKFLOW_KEY), {});
    }

    function saveWorkflowMap(map) {
        localStorage.setItem(WORKFLOW_KEY, JSON.stringify(map || {}));
    }

    function setWorkflowState(leaveId, patch) {
        const key = String(leaveId || '').trim();
        if (!key) return;
        const all = getWorkflowMap();
        const previous = all[key] || {};
        all[key] = Object.assign({}, previous, patch, {
            updatedAt: new Date().toISOString()
        });
        saveWorkflowMap(all);
    }

    function getWorkflowState(leaveRequest) {
        const all = getWorkflowMap();
        const key = String(leaveRequest && (leaveRequest.leave_id || leaveRequest.id)).trim();
        const stored = key ? all[key] : null;

        if (stored && stored.stage) {
            return stored;
        }

        const status = String((leaveRequest && (leaveRequest.leave_status || leaveRequest.status)) || 'Pending').toLowerCase();
        if (status === 'approved') {
            return {
                stage: 'NOTIFIED_APPROVED',
                stageLabel: 'Employee Notified (Approved)'
            };
        }
        if (status === 'rejected') {
            return {
                stage: 'NOTIFIED_REJECTED',
                stageLabel: 'Employee Notified (Rejected)'
            };
        }
        return {
            stage: 'DEPT_REVIEW',
            stageLabel: 'Department Head Review'
        };
    }

    function getWorkflowBadge(stage) {
        const map = {
            DEPT_REVIEW: { cls: 'bg-warning-subtle text-warning', label: 'Department Review' },
            ENDORSED: { cls: 'bg-info-subtle text-info', label: 'Endorsed to HR' },
            HR_VALIDATION: { cls: 'bg-primary-subtle text-primary', label: 'HR Validation' },
            AUTO_REJECTED: { cls: 'bg-danger-subtle text-danger', label: 'Auto Rejected' },
            NOTIFIED_REJECTED: { cls: 'bg-danger-subtle text-danger', label: 'Notified (Rejected)' },
            NOTIFIED_APPROVED: { cls: 'bg-success-subtle text-success', label: 'Notified (Approved)' }
        };
        return map[stage] || { cls: 'bg-secondary-subtle text-secondary', label: stage || 'Pending' };
    }

    function getWorkflowStageFromStatus(status) {
        const s = String(status || '').toLowerCase();
        if (s === 'approved') return 'NOTIFIED_APPROVED';
        if (s === 'rejected') return 'NOTIFIED_REJECTED';
        return 'DEPT_REVIEW';
    }

    function getWorkflowLabelFromStatus(status) {
        const s = String(status || '').toLowerCase();
        if (s === 'approved') return 'Notified (Approved)';
        if (s === 'rejected') return 'Notified (Rejected)';
        return 'Department Review';
    }

    // Fetch data from the current page (since we're already in the PHP file)
    function getPageData() {
        // This function will read data from the DOM or use global variables
        // For now, we'll just return an empty object and let the renderers use the existing DOM
        return {};
    }

    // Dashboard Renderer
    registry.renderLeaveDashboard = function (container) {
        // Since we're already in the PHP file with data, we'll just show a message
        // The actual dashboard is already rendered by PHP
        container.innerHTML = `
            <div class="alert alert-info">
                <i class="fas fa-info-circle me-2"></i>
                Dashboard data is displayed above. This submodule provides additional workflow visualization.
            </div>
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white">
                    <h5 class="mb-0"><i class="fas fa-diagram-project text-primary me-2"></i>Workflow Status</h5>
                </div>
                <div class="card-body">
                    <p class="text-muted mb-0">Workflow states are tracked per request. Approve or reject requests to update their workflow stage.</p>
                </div>
            </div>
        `;
    };

    // Leave Request Renderer
    registry.renderLeaveRequest = function (container) {
        container.innerHTML = `
            <div class="alert alert-success">
                <i class="fas fa-check-circle me-2"></i>
                Use the form above to submit new leave requests. Your requests will be reviewed by department heads.
            </div>
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white">
                    <h5 class="mb-0"><i class="fas fa-clock text-primary me-2"></i>Request Processing</h5>
                </div>
                <div class="card-body">
                    <ol class="mb-0">
                        <li class="mb-2">Submit your leave request with complete details</li>
                        <li class="mb-2">Department head reviews the request</li>
                        <li class="mb-2">HR validates against policy and balance</li>
                        <li class="mb-2">Employee receives notification of decision</li>
                    </ol>
                </div>
            </div>
        `;
    };

    // Leave Approval Renderer - Enhanced with workflow tracking
    registry.renderLeaveApproval = function (container) {
        // Get all pending requests from the table
        const table = document.getElementById('approvalTable');
        if (!table) {
            container.innerHTML = `
                <div class="alert alert-warning">
                    <i class="fas fa-exclamation-triangle me-2"></i>
                    No approval table found. Please refresh the page.
                </div>
            `;
            return;
        }

        // Add workflow status column to the table if it doesn't exist
        const thead = table.querySelector('thead tr');
        if (thead && thead.children.length === 8) {
            // Add workflow column header
            const th = document.createElement('th');
            th.textContent = 'Workflow';
            thead.appendChild(th);
        }

        // Update each row with workflow status
        const tbody = table.querySelector('tbody');
        if (tbody) {
            const rows = tbody.querySelectorAll('tr');
            rows.forEach(row => {
                if (row.children.length === 8) {
                    const leaveIdCell = row.querySelector('td:first-child');
                    const statusCell = row.querySelector('td:nth-child(5)'); // Status is column 5
                    
                    if (leaveIdCell && statusCell) {
                        // Try to find leave_id from the form
                        const approveForm = row.querySelector('form input[name="leave_id"]');
                        const leaveId = approveForm ? approveForm.value : null;
                        
                        // Get workflow state from localStorage
                        let workflowStage = 'DEPT_REVIEW';
                        let workflowLabel = 'Department Review';
                        
                        if (leaveId) {
                            const stored = getWorkflowState({ id: leaveId, status: 'Pending' });
                            workflowStage = stored.stage || 'DEPT_REVIEW';
                            workflowLabel = stored.stageLabel || 'Department Review';
                        }
                        
                        const badge = getWorkflowBadge(workflowStage);
                        const workflowCell = document.createElement('td');
                        workflowCell.innerHTML = `<span class="badge ${badge.cls} workflow-badge">${workflowLabel}</span>`;
                        row.appendChild(workflowCell);
                    }
                }
            });
        }

        container.innerHTML = `
            <div class="alert alert-primary">
                <i class="fas fa-info-circle me-2"></i>
                Approve or reject pending requests. Approvals will automatically update leave balances.
            </div>
        `;

        // Add click handlers to approve/reject buttons to track workflow
        document.querySelectorAll('form[action*="update_status"]').forEach(form => {
            form.addEventListener('submit', function(e) {
                const leaveId = this.querySelector('input[name="leave_id"]')?.value;
                const status = this.querySelector('input[name="status"]')?.value;
                
                if (leaveId && status) {
                    const workflowStage = status === 'Approved' ? 'NOTIFIED_APPROVED' : 'NOTIFIED_REJECTED';
                    const workflowLabel = status === 'Approved' ? 'Notified (Approved)' : 'Notified (Rejected)';
                    
                    setWorkflowState(leaveId, {
                        stage: workflowStage,
                        stageLabel: workflowLabel,
                        lane: 'HR System',
                        note: `${status} by HR on ${new Date().toLocaleDateString()}`
                    });
                }
            });
        });
    };

    // Leave Balance Renderer
    registry.renderLeaveBalance = function (container) {
        container.innerHTML = `
            <div class="alert alert-info">
                <i class="fas fa-info-circle me-2"></i>
                Leave balances are automatically updated when requests are approved.
            </div>
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white">
                    <h5 class="mb-0"><i class="fas fa-calculator text-primary me-2"></i>Balance Calculation</h5>
                </div>
                <div class="card-body">
                    <p><strong>Remaining = Allotted - Used</strong></p>
                    <p class="text-muted mb-0">Balances are updated in real-time as approvals are processed.</p>
                </div>
            </div>
        `;
    };

    // Leave Policy Renderer
    registry.renderLeavePolicy = function (container) {
        container.innerHTML = `
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white">
                    <h5 class="mb-0"><i class="fas fa-scale-balanced text-primary me-2"></i>Leave Policy Guidelines</h5>
                </div>
                <div class="card-body">
                    <h6>Approval Workflow:</h6>
                    <ol>
                        <li><strong>Department Review</strong> - Initial review by department head</li>
                        <li><strong>HR Validation</strong> - Check policy compliance and leave balance</li>
                        <li><strong>Notification</strong> - Employee notified of decision</li>
                    </ol>
                    
                    <h6 class="mt-3">Leave Rules:</h6>
                    <ul>
                        <li>Requests exceeding available balance are automatically rejected</li>
                        <li>Medical certificate required for sick leave > 2 days</li>
                        <li>Emergency leave requires immediate notification</li>
                        <li>Vacation leave requires 7 days notice</li>
                    </ul>
                </div>
            </div>
        `;
    };

    // Leave Reports Renderer
    registry.renderLeaveReports = function (container) {
        // Get current stats from the dashboard
        const totalRequests = document.querySelector('.bg-primary .mb-0')?.textContent || '0';
        const pending = document.querySelector('.bg-warning .mb-0')?.textContent || '0';
        const approved = document.querySelector('.bg-success .mb-0')?.textContent || '0';
        const rejected = document.querySelector('.bg-danger .mb-0')?.textContent || '0';

        container.innerHTML = `
            <div class="row g-4 mb-4">
                <div class="col-md-3">
                    <div class="card border-0 shadow-sm bg-light">
                        <div class="card-body">
                            <h6 class="text-muted mb-2">Total Requests</h6>
                            <h3>${totalRequests}</h3>
                        </div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="card border-0 shadow-sm bg-light">
                        <div class="card-body">
                            <h6 class="text-muted mb-2">Pending</h6>
                            <h3>${pending}</h3>
                        </div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="card border-0 shadow-sm bg-light">
                        <div class="card-body">
                            <h6 class="text-muted mb-2">Approved</h6>
                            <h3>${approved}</h3>
                        </div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="card border-0 shadow-sm bg-light">
                        <div class="card-body">
                            <h6 class="text-muted mb-2">Rejected</h6>
                            <h3>${rejected}</h3>
                        </div>
                    </div>
                </div>
            </div>
            
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white">
                    <h5 class="mb-0"><i class="fas fa-file-export text-primary me-2"></i>Export Options</h5>
                </div>
                <div class="card-body">
                    <p>Use the export button in the reports tab above to download data as CSV.</p>
                    <button class="btn btn-primary" onclick="window.exportReport()">
                        <i class="fas fa-download me-2"></i>Export Current Report
                    </button>
                </div>
            </div>
        `;
    };

})(window.HRSubmodules);

// Initialize submodule navigation
(function () {
    'use strict';

    const container = document.getElementById('lmSubmoduleContainer');
    
    // If container doesn't exist, we're in the integrated view, so we don't need to render submodules
    if (!container) {
        return;
    }

    const buttons = Array.prototype.slice.call(document.querySelectorAll('button[data-submodule]'));

    const rendererMap = {
        'Leave Dashboard': 'renderLeaveDashboard',
        'Leave Request': 'renderLeaveRequest',
        'Leave Approval': 'renderLeaveApproval',
        'Leave Balance': 'renderLeaveBalance',
        'Leave Policy': 'renderLeavePolicy',
        'Leave Reports': 'renderLeaveReports'
    };

    function setActiveButton(activeName) {
        buttons.forEach(function (button) {
            button.classList.toggle('active', button.getAttribute('data-submodule') === activeName);
        });
    }

    function renderSubmodule(name) {
        if (!container) return;

        const rendererName = rendererMap[name];
        const renderer = rendererName && window.HRSubmodules ? window.HRSubmodules[rendererName] : null;

        if (typeof renderer === 'function') {
            try {
                renderer(container);
            } catch (error) {
                console.error('Leave submodule render failed:', error);
                container.innerHTML = '<div class="alert alert-danger mb-0">Unable to load submodule.</div>';
            }
        } else {
            container.innerHTML = '<div class="alert alert-warning mb-0">Submodule renderer not available.</div>';
        }

        setActiveButton(name);
    }

    buttons.forEach(function (button) {
        button.addEventListener('click', function () {
            renderSubmodule(button.getAttribute('data-submodule'));
        });
    });

    // Load initial submodule based on active tab
    const activeTab = document.querySelector('.tab-pane.show.active')?.id;
    if (activeTab) {
        const tabName = activeTab.charAt(0).toUpperCase() + activeTab.slice(1);
        renderSubmodule('Leave ' + tabName);
    } else {
        renderSubmodule('Leave Dashboard');
    }
})();