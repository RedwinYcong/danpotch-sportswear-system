/*
 * PRODUCTION — authenticated, database-backed production management.
 * All authoritative data comes from the production, orders, and users APIs.
 * No browser storage is used for production records, credentials, or tokens.
 */

document.addEventListener("DOMContentLoaded", function () {
    const STATUSES = [
        "Pending", "Design Preparation", "Design Approved", "In Production",
        "Quality Checking", "Ready for Pickup", "Completed"
    ];
    const REJECTABLE_STATUSES = ["In Production", "Quality Checking"];
    const PRE_RELEASE_STATUSES = ["Pending", "Design Preparation", "Design Approved"];
    const FULL_READ_ONLY_STATUSES = ["Ready for Pickup", "Completed"];

    // Small local helpers keep this module independent of shared script order.
    // They mirror the safe textContent-based behavior of the shared helpers.
    function notify(message) {
        const element = document.getElementById("notification");
        if (!element) return;
        element.textContent = String(message);
        element.hidden = false;
    }
    function cell(row, value) {
        const td = document.createElement("td");
        td.textContent = String(value === undefined || value === null ? "" : value);
        row.appendChild(td);
        return td;
    }
    function actionButton(parent, label, callback) {
        const button = document.createElement("button");
        button.type = "button";
        button.textContent = String(label);
        button.addEventListener("click", callback);
        parent.appendChild(button);
        return button;
    }
    function setSelect(select, options, selected) {
        select.replaceChildren();
        options.forEach(function (option) {
            const element = document.createElement("option");
            element.value = option.value;
            element.textContent = option.label;
            select.appendChild(element);
        });
        if (selected !== undefined) select.value = selected;
    }

    const byId = function (id) { return document.getElementById(id); };
    const search = byId("search");
    const filter = byId("filter");
    const records = byId("records");
    const emptyState = byId("empty-state");
    const summaryLine = byId("production-summary");
    const refreshButton = byId("refresh-button");
    const userRole = byId("user-role");

    const detailDialog = byId("detail-dialog");
    const detailContent = byId("detail-content");
    const detailTitle = byId("detail-title");
    const detailRefresh = byId("detail-refresh");

    const assignmentDialog = byId("assignment-dialog");
    const assignmentForm = byId("assignment-form");
    const assignmentTask = byId("assignment-task");
    const assignmentEmployee = byId("assignment-employee");
    const assignmentPieces = byId("assignment-pieces");
    const assignmentError = byId("assignment-error");
    const assignmentSave = byId("save-assignment");

    const laborDialog = byId("labor-dialog");
    const laborForm = byId("labor-form");
    const laborAssignment = byId("labor-assignment");
    const laborStaff = byId("labor-staff");
    const laborAssigned = byId("labor-assigned");
    const laborDate = byId("labor-date");
    const laborPieces = byId("labor-pieces");
    const laborNotes = byId("labor-notes");
    const laborError = byId("labor-error");
    const laborSave = byId("save-labor");

    const rejectDialog = byId("reject-dialog");
    const rejectForm = byId("reject-form");
    const rejectReason = byId("reject-reason");
    const rejectQuantity = byId("reject-quantity");
    const rejectTask = byId("reject-task");
    const rejectError = byId("reject-error");
    const rejectSave = byId("save-reject");

    const rejectCompleteDialog = byId("reject-complete-dialog");
    const rejectCompleteForm = byId("reject-complete-form");
    const rejectCompleteSelect = byId("reject-complete-select");
    const rejectCompleteNotes = byId("reject-complete-notes");
    const rejectCompleteError = byId("reject-complete-error");
    const rejectCompleteSave = byId("save-reject-complete");

    let sessionUser = null;
    let isOwner = false;
    let orders = [];
    let employees = [];
    let currentOrder = null;
    let mutationPending = false;
    let refreshLocked = false;
    let formOrderId = null;
    let queueGeneration = 0;
    let detailGeneration = 0;
    let summaryGeneration = 0;

    function setDetailMessage(message) {
        if (!detailDialog.open) return;
        let banner = document.getElementById("production-detail-message");
        if (!banner) {
            banner = document.createElement("p");
            banner.id = "production-detail-message";
            banner.className = "status";
            detailDialog.insertBefore(banner, detailContent);
        }
        banner.textContent = message || "";
    }

    function activeMutationError() {
        const pairs = [
            [assignmentDialog, assignmentError], [laborDialog, laborError],
            [rejectDialog, rejectError], [rejectCompleteDialog, rejectCompleteError]
        ];
        for (const pair of pairs) if (pair[0].open) return pair[1];
        return null;
    }

    function showMessage(message) {
        notify(message);
        setDetailMessage(message);
        const target = activeMutationError();
        if (target) target.textContent = message;
    }

    function handleError(error, target) {
        if (error.status === 401 || error.code === "AUTHENTICATION_REQUIRED") {
            window.location.replace("login.html");
            return;
        }
        if (error.code === "PASSWORD_CHANGE_REQUIRED") {
            window.location.replace("change-password.html");
            return;
        }
        if (error.status === 403 || error.code === "PERMISSION_DENIED" ||
            error.code === "CSRF_FAILED") {
            const message = error.message || "The request could not be verified or authorized.";
            if (target) target.textContent = message;
            else showMessage(message);
            return;
        }
        const message = error.message || "The request could not be completed.";
        if (target) target.textContent = message;
        else showMessage(message);
    }

    function element(tag, text, className) {
        const node = document.createElement(tag);
        if (text !== null && text !== undefined) node.textContent = String(text);
        if (className) node.className = className;
        return node;
    }

    function toCents(value) {
        const match = /^(-?)(\d+)(?:\.(\d{1,2}))?$/.exec(
            String(value === null || value === undefined ? "0" : value)
        );
        if (!match) return 0n;
        const cents = BigInt(match[2]) * 100n + BigInt(((match[3] || "") + "00").slice(0, 2));
        return match[1] === "-" ? -cents : cents;
    }

    function formatMoney(value) {
        const cents = toCents(value);
        const negative = cents < 0n;
        const absolute = negative ? -cents : cents;
        const whole = (absolute / 100n).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ",");
        return (negative ? "-₱" : "₱") + whole + "." + (absolute % 100n).toString().padStart(2, "0");
    }

    function validMoney(value) {
        return typeof value === "string" && /^\d+\.\d{2}$/.test(value);
    }

    function laborEmployeeName(entry, task) {
        if (typeof entry.employeeName === "string" && entry.employeeName !== "") return entry.employeeName;
        const assignment = (task.assignments || []).find(function (item) {
            return item.id === entry.assignmentId;
        });
        return assignment && assignment.employeeName ? assignment.employeeName : "Unknown employee";
    }

    function today() {
        const now = new Date();
        return now.getFullYear() + "-" +
            String(now.getMonth() + 1).padStart(2, "0") + "-" +
            String(now.getDate()).padStart(2, "0");
    }

    function taskProgress(order) {
        let required = 0;
        let completed = 0;
        (order.tasks || []).forEach(function (task) {
            required += Number(task.requiredPieces) || 0;
            completed += Number(task.completedPieces) || 0;
        });
        return { required: required, completed: completed };
    }

    function setBusy(button, busy) {
        if (!button) return;
        button.disabled = busy;
    }

    function eligibleLaborAssignments() {
        return visibleAssignments().filter(function (assignment) {
            return assignment.taskStatus !== "Completed";
        });
    }

    function matchingLabor(assignmentId, workDate) {
        if (!currentOrder) return null;
        for (const task of currentOrder.tasks || []) {
            for (const entry of task.laborEntries || []) {
                if (entry.assignmentId === assignmentId && entry.workDate === workDate) return entry;
            }
        }
        return null;
    }

    function visibleAssignments() {
        const result = [];
        (currentOrder && currentOrder.tasks || []).forEach(function (task) {
            (task.assignments || []).forEach(function (assignment) {
                if (!isOwner && assignment.employeeId !== sessionUser.id) return;
                result.push({
                    id: assignment.id,
                    employeeId: assignment.employeeId,
                    employeeName: assignment.employeeName,
                    assignedPieces: assignment.assignedPieces,
                    recordedPieces: assignment.recordedPieces,
                    taskType: task.taskType,
                    taskStatus: task.status
                });
            });
        });
        return result;
    }

    function renderQueue() {
        const query = search.value.trim().toLowerCase();
        const status = filter.value;
        const visible = orders.filter(function (order) {
            if (status && order.orderStatus !== status) return false;
            if (!query) return true;
            return (order.id + " " + (order.team || "") + " " + (order.customerId || ""))
                .toLowerCase().includes(query);
        });
        records.replaceChildren();
        visible.forEach(function (order) {
            const row = document.createElement("tr");
            cell(row, order.id);
            cell(row, order.team || "—");
            cell(row, order.orderStatus);
            const progress = taskProgress(order);
            cell(row, progress.required
                ? progress.completed + " / " + progress.required + " pcs"
                : "Not released");
            cell(row, order.unresolvedRejectCount + " (" + order.unresolvedRejectQuantity + " pcs)");
            cell(row, order.dueDate || "—");
            const actions = document.createElement("td");
            actionButton(actions, "Details", function () { openDetail(order.id); });
            row.appendChild(actions);
            records.appendChild(row);
        });
        emptyState.hidden = visible.length !== 0;
        summaryLine.textContent = "Production orders: " + orders.length +
            (orders.length === 0 ? ". Orders appear here after production is released." : ".");
    }

    async function loadQueue() {
        const generation = ++queueGeneration;
        const data = await DanpotchAuth.request("api/production/index.php", "GET");
        if (generation !== queueGeneration) return;
        orders = Array.isArray(data.orders) ? data.orders : [];
        renderQueue();
    }

    function section(titleText) {
        const wrap = element("section", null, "prod-task");
        wrap.appendChild(element("h3", titleText));
        return wrap;
    }

    function renderDetail() {
        if (!currentOrder) return;
        const order = currentOrder;
        const generation = detailGeneration;
        detailTitle.textContent = order.id + " — Production Details";
        detailContent.replaceChildren();

        const info = element("div", null, "summary-line");
        info.appendChild(element("span", "Status: " + order.orderStatus));
        info.appendChild(element("span", "Lifecycle: " + order.lifecycle));
        info.appendChild(element("span", "Customer: " + (order.customerId || "—")));
        info.appendChild(element("span", "Product: " + (order.productId || "—")));
        info.appendChild(element("span", "Quantity: " + order.quantity));
        info.appendChild(element("span", "Due: " + (order.dueDate || "—")));
        detailContent.appendChild(info);

        const active = order.lifecycle === "active";
        const fullReadOnly = !active || FULL_READ_ONLY_STATUSES.includes(order.orderStatus);
        const eligibleTasks = (order.tasks || []).filter(function (task) {
            return task.status !== "Completed";
        });
        const canAssign = !refreshLocked && isOwner && active && order.orderStatus === "In Production" &&
            eligibleTasks.length > 0;
        const canLabor = !refreshLocked && active && order.orderStatus === "In Production" &&
            eligibleLaborAssignments().length > 0;
        const canReject = !refreshLocked && active && REJECTABLE_STATUSES.includes(order.orderStatus);
        const needsWork = (order.rejects || []).some(function (reject) {
            return reject.status === "Needs Redo";
        });

        const actions = element("div", null, "prod-actions");
        if (canAssign) actionButton(actions, "Assign Staff", openAssignmentDialog);
        if (canLabor) actionButton(actions, "Record Labor", openLaborDialog);
        if (canReject) actionButton(actions, "Report Reject", openRejectDialog);
        if (canReject && needsWork) actionButton(actions, "Complete Reject", openRejectCompleteDialog);
        detailContent.appendChild(actions);

        if (!active) {
            detailContent.appendChild(element("p",
                "This order is " + order.lifecycle + " and its production records are read-only.", "hint"));
        } else if (fullReadOnly) {
            detailContent.appendChild(element("p",
                "Production records for this order are read-only.", "hint"));
        } else if (order.orderStatus === "Quality Checking") {
            detailContent.appendChild(element("p",
                "Quality Checking permits reject reporting and completion. Assignments and labor are closed.", "hint"));
        } else if (PRE_RELEASE_STATUSES.includes(order.orderStatus)) {
            detailContent.appendChild(element("p",
                "Production has not been released for this order yet.", "hint"));
        }

        if (refreshLocked) {
            const banner = element("div", null, "prod-summary");
            banner.appendChild(element("p",
                "A change was saved, but the displayed data could not be refreshed. " +
                "Mutations are paused until you reload authoritative data.", "status"));
            actionButton(banner, "Refresh data", retryRefresh);
            detailContent.appendChild(banner);
        }

        if (!order.tasks || order.tasks.length === 0) {
            detailContent.appendChild(element("p",
                "No production tasks exist. Approve the line-up and advance the order through " +
                "the Orders page to create tasks.", "hint"));
        } else {
            const taskGrid = element("div", null, "prod-grid");
            (order.tasks || []).forEach(function (task) {
                const card = section(task.taskType + " — " + task.status);
                card.appendChild(element("p",
                    "Required: " + task.requiredPieces +
                    " | Completed: " + task.completedPieces +
                    " | Remaining: " + Math.max(0, task.requiredPieces - task.completedPieces) +
                    " | Status: " + task.status));
                card.appendChild(element("p",
                    "Started: " + (task.startedAt || "—") + " | Completed: " + (task.completedAt || "—")));
                if (task.unresolvedRejectQuantity > 0) {
                    card.appendChild(element("p", "Unresolved rejects: " + task.unresolvedRejectQuantity, "status"));
                }
                const assignmentList = element("ul");
                if ((task.assignments || []).length === 0) {
                    assignmentList.appendChild(element("li", "No assignments recorded."));
                } else {
                    task.assignments.forEach(function (assignment) {
                        assignmentList.appendChild(element("li",
                            assignment.employeeName + " — assigned " + assignment.assignedPieces +
                            ", recorded " + assignment.recordedPieces));
                    });
                }
                card.appendChild(element("h4", "Assignments"));
                card.appendChild(assignmentList);

                const laborList = element("ul");
                if ((task.laborEntries || []).length === 0) {
                    laborList.appendChild(element("li", "No labor recorded."));
                } else {
                    task.laborEntries.forEach(function (entry) {
                        let line = entry.workDate + " — " + laborEmployeeName(entry, task) +
                            ": " + entry.piecesCompleted + " pcs";
                        if (isOwner) {
                            if (validMoney(entry.laborRate) && validMoney(entry.laborCost)) {
                                line += " | Rate " + formatMoney(entry.laborRate) +
                                    " | Cost " + formatMoney(entry.laborCost);
                            } else {
                                line += " | Cost details unavailable";
                            }
                        }
                        laborList.appendChild(element("li", line + (entry.notes ? " | " + entry.notes : "")));
                    });
                }
                card.appendChild(element("h4", "Labor Entries"));
                card.appendChild(laborList);
                taskGrid.appendChild(card);
            });
            detailContent.appendChild(taskGrid);
        }

        const rejectSection = section("Rejects — " + order.unresolvedRejectCount + " unresolved");
        const rejectList = element("ul");
        if ((order.rejects || []).length === 0) {
            rejectList.appendChild(element("li", "No rejects reported."));
        } else {
            order.rejects.forEach(function (reject) {
                const line = reject.id + " — " + reject.status + " — " + reject.quantity +
                    " pcs — " + reject.reason + (reject.productionTaskId ? " (" + reject.productionTaskId + ")" : "");
                rejectList.appendChild(element("li", line +
                    (reject.resolutionNotes ? " | Resolution: " + reject.resolutionNotes : "")));
            });
        }
        rejectSection.appendChild(rejectList);
        detailContent.appendChild(rejectSection);

        if (isOwner && (order.tasks || []).length > 0) {
            const holder = element("div", null, "prod-summary");
            holder.appendChild(element("p", "Loading authorized labor cost summary…", "hint"));
            detailContent.appendChild(holder);
            loadSummary(order.id, generation, holder);
        }
    }

    async function loadSummary(orderId, generation, holder) {
        const localGeneration = ++summaryGeneration;
        try {
            const data = await DanpotchAuth.request(
                "api/production/summary.php?orderId=" + encodeURIComponent(orderId), "GET"
            );
            if (localGeneration !== summaryGeneration || generation !== detailGeneration) return;
            holder.replaceChildren();
            holder.appendChild(element("h3", "Actual Recorded Labor Cost"));
            holder.appendChild(element("p",
                "This is recorded labor only. It is separate from the order's estimated production cost and is not added to it.", "hint"));
            const renderRows = function (title, rows, key) {
                holder.appendChild(element("h4", title));
                const list = element("ul");
                (rows || []).forEach(function (row) {
                    const cost = validMoney(row.laborCost)
                        ? formatMoney(row.laborCost) : "cost unavailable";
                    list.appendChild(element("li",
                        String(row[key] || "—") + " — " + row.piecesCompleted +
                        " pcs — " + cost));
                });
                if ((rows || []).length === 0) list.appendChild(element("li", "None."));
                holder.appendChild(list);
            };
            renderRows("By Production Task", data.byTask, "taskType");
            renderRows("By Staff Member", data.byStaff, "employeeName");
            renderRows("By Order", data.byOrder, "orderId");
            const total = data.total && validMoney(data.total.laborCost)
                ? formatMoney(data.total.laborCost) : "unavailable";
            holder.appendChild(element("p", "Total actual labor cost: " + total));
        } catch (error) {
            if (localGeneration === summaryGeneration && generation === detailGeneration) {
                holder.replaceChildren();
                handleError(error, null);
            }
        }
    }

    async function openDetail(orderId, propagateFailure) {
        const generation = ++detailGeneration;
        summaryGeneration++;
        const staleMessage = document.getElementById("production-detail-message");
        if (staleMessage) staleMessage.textContent = "";
        if (currentOrder && currentOrder.id !== orderId) {
            closeMutationDialogs();
            formOrderId = null;
        }
        try {
            const data = await DanpotchAuth.request(
                "api/production/index.php?orderId=" + encodeURIComponent(orderId), "GET"
            );
            if (generation !== detailGeneration) return;
            const found = (data.orders || []).find(function (order) { return order.id === orderId; });
            if (!found) {
                showMessage("That production order is no longer available.");
                return;
            }
            currentOrder = found;
            renderDetail();
            if (!detailDialog.open) detailDialog.showModal();
        } catch (error) {
            if (generation !== detailGeneration) return;
            if (propagateFailure === true) throw error;
            handleError(error);
        }
    }

    function closeMutationDialogs() {
        [assignmentDialog, laborDialog, rejectDialog, rejectCompleteDialog].forEach(function (dialog) {
            if (dialog.open) dialog.close();
        });
    }

    function openAssignmentDialog() {
        if (refreshLocked || !currentOrder || !isOwner || currentOrder.orderStatus !== "In Production" ||
            currentOrder.lifecycle !== "active") return;
        assignmentError.textContent = "";
        const tasks = (currentOrder.tasks || []).filter(function (task) {
            return task.status !== "Completed";
        });
        if (tasks.length === 0 || employees.length === 0) {
            notify("No assignable task or active employee is available.");
            return;
        }
        setSelect(assignmentTask, tasks.map(function (task) {
            return { value: task.id, label: task.taskType + " (" + (task.requiredPieces - task.completedPieces) + " pcs remaining)" };
        }));
        setSelect(assignmentEmployee, employees.map(function (employee) {
            return { value: employee.id, label: employee.fullName + " (" + employee.username + ")" };
        }));
        assignmentPieces.value = "1";
        formOrderId = currentOrder.id;
        assignmentDialog.showModal();
    }

    function openLaborDialog() {
        if (refreshLocked || !currentOrder || currentOrder.orderStatus !== "In Production" ||
            currentOrder.lifecycle !== "active") return;
        laborError.textContent = "";
        const assignments = eligibleLaborAssignments();
        if (assignments.length === 0) {
            notify("There is no assignment available for labor recording.");
            return;
        }
        setSelect(laborAssignment, assignments.map(function (assignment) {
            return {
                value: assignment.id,
                label: assignment.taskType + " — " + assignment.employeeName +
                    " (" + assignment.assignedPieces + " assigned)"
            };
        }));
        laborDate.value = today();
        syncLaborFields();
        formOrderId = currentOrder.id;
        laborDialog.showModal();
    }

    function syncLaborFields() {
        const assignment = visibleAssignments().find(function (item) {
            return item.id === laborAssignment.value;
        });
        laborStaff.value = assignment ? assignment.employeeName : "";
        laborAssigned.value = assignment && assignment.assignedPieces !== null
            ? String(assignment.assignedPieces) : "—";
        const existing = matchingLabor(laborAssignment.value, laborDate.value);
        laborPieces.value = existing ? String(existing.piecesCompleted) : "1";
        laborNotes.value = existing && existing.notes ? existing.notes : "";
    }

    function openRejectDialog() {
        if (refreshLocked || !currentOrder || currentOrder.lifecycle !== "active" ||
            !REJECTABLE_STATUSES.includes(currentOrder.orderStatus)) return;
        rejectError.textContent = "";
        rejectReason.value = "";
        rejectQuantity.value = "1";
        setSelect(rejectTask, [{ value: "", label: "None (order-level defect)" }].concat(
            (currentOrder.tasks || []).map(function (task) {
                return { value: task.id, label: task.taskType + " (" + task.id + ")" };
            })
        ), "");
        formOrderId = currentOrder.id;
        rejectDialog.showModal();
    }

    function openRejectCompleteDialog() {
        if (refreshLocked || !currentOrder || currentOrder.lifecycle !== "active" ||
            !REJECTABLE_STATUSES.includes(currentOrder.orderStatus)) return;
        rejectCompleteError.textContent = "";
        const open = (currentOrder.rejects || []).filter(function (reject) {
            return reject.status === "Needs Redo";
        });
        if (open.length === 0) {
            notify("There are no unresolved rejects to complete.");
            return;
        }
        setSelect(rejectCompleteSelect, open.map(function (reject) {
            return {
                value: reject.id,
                label: reject.id + " — " + reject.quantity + " pcs — " + reject.reason
            };
        }));
        rejectCompleteNotes.value = "";
        formOrderId = currentOrder.id;
        rejectCompleteDialog.showModal();
    }

    function handleRefreshFailure(error) {
        refreshLocked = true;
        const code = error && error.code ? " (" + error.code + ")" : "";
        showMessage("The operation was saved, but the display could not be refreshed" + code +
            ". Use Refresh data to reload before making more changes.");
        if (detailDialog.open && currentOrder) renderDetail();
    }

    async function retryRefresh() {
        if (mutationPending) return;
        mutationPending = true;
        try {
            await loadQueue();
            if (currentOrder && detailDialog.open) await openDetail(currentOrder.id, true);
            refreshLocked = false;
            if (currentOrder && detailDialog.open) renderDetail();
            showMessage("Authoritative data refreshed.");
        } catch (error) {
            handleRefreshFailure(error);
        } finally {
            mutationPending = false;
        }
    }

    async function afterMutation(dialog) {
        if (dialog.open) dialog.close();
        formOrderId = null;
        showMessage("Operation saved successfully.");
        try {
            await loadQueue();
            if (currentOrder && detailDialog.open) await openDetail(currentOrder.id, true);
            refreshLocked = false;
            if (currentOrder && detailDialog.open) renderDetail();
        } catch (error) {
            handleRefreshFailure(error);
        }
    }

    function boundOrderStillValid() {
        if (!currentOrder || formOrderId !== currentOrder.id) {
            showMessage("The selected order changed. Reopen Production Details and try again.");
            closeMutationDialogs();
            formOrderId = null;
            return false;
        }
        if (refreshLocked) {
            showMessage("Refresh the displayed data before making another change.");
            return false;
        }
        return true;
    }

    assignmentForm.addEventListener("submit", async function (event) {
        event.preventDefault();
        if (mutationPending || !boundOrderStillValid()) return;
        mutationPending = true;
        setBusy(assignmentSave, true);
        assignmentError.textContent = "";
        let saved = false;
        try {
            await DanpotchAuth.request("api/production/assignments.php", "POST", {
                taskId: assignmentTask.value,
                employeeId: assignmentEmployee.value,
                assignedPieces: assignmentPieces.value.trim()
            });
            saved = true;
            await afterMutation(assignmentDialog);
        } catch (error) {
            if (saved) handleRefreshFailure(error);
            else handleError(error, assignmentError);
        } finally {
            mutationPending = false;
            setBusy(assignmentSave, false);
        }
    });

    laborForm.addEventListener("submit", async function (event) {
        event.preventDefault();
        if (mutationPending || !boundOrderStillValid()) return;
        mutationPending = true;
        setBusy(laborSave, true);
        laborError.textContent = "";
        const payload = {
            assignmentId: laborAssignment.value,
            piecesCompleted: laborPieces.value.trim(),
            workDate: laborDate.value,
            notes: laborNotes.value
        };
        let saved = false;
        try {
            await DanpotchAuth.request("api/production/labor.php", "POST", payload);
            saved = true;
            await afterMutation(laborDialog);
        } catch (error) {
            if (saved) handleRefreshFailure(error);
            else handleError(error, laborError);
        } finally {
            mutationPending = false;
            setBusy(laborSave, false);
        }
    });

    rejectForm.addEventListener("submit", async function (event) {
        event.preventDefault();
        if (mutationPending || !boundOrderStillValid()) return;
        mutationPending = true;
        setBusy(rejectSave, true);
        rejectError.textContent = "";
        const payload = {
            action: "report",
            orderId: formOrderId,
            reason: rejectReason.value.trim(),
            quantity: rejectQuantity.value.trim()
        };
        if (rejectTask.value) payload.productionTaskId = rejectTask.value;
        let saved = false;
        try {
            await DanpotchAuth.request("api/production/rejects.php", "POST", payload);
            saved = true;
            await afterMutation(rejectDialog);
        } catch (error) {
            if (saved) handleRefreshFailure(error);
            else handleError(error, rejectError);
        } finally {
            mutationPending = false;
            setBusy(rejectSave, false);
        }
    });

    rejectCompleteForm.addEventListener("submit", async function (event) {
        event.preventDefault();
        if (mutationPending || !boundOrderStillValid()) return;
        mutationPending = true;
        setBusy(rejectCompleteSave, true);
        rejectCompleteError.textContent = "";
        let saved = false;
        try {
            await DanpotchAuth.request("api/production/rejects.php", "POST", {
                action: "complete",
                id: rejectCompleteSelect.value,
                resolutionNotes: rejectCompleteNotes.value
            });
            saved = true;
            await afterMutation(rejectCompleteDialog);
        } catch (error) {
            if (saved) handleRefreshFailure(error);
            else handleError(error, rejectCompleteError);
        } finally {
            mutationPending = false;
            setBusy(rejectCompleteSave, false);
        }
    });

    laborAssignment.addEventListener("change", syncLaborFields);
    laborDate.addEventListener("change", syncLaborFields);
    search.addEventListener("input", renderQueue);
    filter.addEventListener("change", renderQueue);
    refreshButton.addEventListener("click", async function () {
        if (refreshLocked) await retryRefresh();
        else {
            try { await loadQueue(); } catch (error) { handleError(error); }
        }
    });
    detailRefresh.addEventListener("click", async function () {
        if (!currentOrder || mutationPending) return;
        if (refreshLocked) await retryRefresh();
        else await openDetail(currentOrder.id);
    });

    [assignmentDialog, laborDialog, rejectDialog, rejectCompleteDialog].forEach(function (dialog) {
        dialog.addEventListener("close", function () { formOrderId = null; });
        dialog.addEventListener("cancel", function (event) {
            if (mutationPending) event.preventDefault();
        });
    });
    byId("close-assignment").addEventListener("click", function () { assignmentDialog.close(); });
    byId("cancel-assignment").addEventListener("click", function () { assignmentDialog.close(); });
    byId("close-labor").addEventListener("click", function () { laborDialog.close(); });
    byId("cancel-labor").addEventListener("click", function () { laborDialog.close(); });
    byId("close-reject").addEventListener("click", function () { rejectDialog.close(); });
    byId("cancel-reject").addEventListener("click", function () { rejectDialog.close(); });
    byId("close-reject-complete").addEventListener("click", function () { rejectCompleteDialog.close(); });
    byId("cancel-reject-complete").addEventListener("click", function () { rejectCompleteDialog.close(); });
    // Native Escape / cancel and any programmatic close must invalidate pending
    // detail and summary work in exactly the same way as the Close button.
    detailDialog.addEventListener("close", function () {
        detailGeneration++;
        summaryGeneration++;
        closeMutationDialogs();
        currentOrder = null;
        formOrderId = null;
    });
    byId("close-detail").addEventListener("click", function () {
        detailGeneration++;
        summaryGeneration++;
        detailDialog.close();
    });

    setSelect(filter, [{ value: "", label: "All statuses" }].concat(
        STATUSES.map(function (status) { return { value: status, label: status }; })
    ));

    (async function initialize() {
        let session;
        try {
            session = await DanpotchAuth.session();
        } catch (error) {
            handleError(error);
            summaryLine.textContent = "Unable to verify your session.";
            return;
        }
        if (!session.authenticated) {
            window.location.replace("login.html");
            return;
        }
        if (session.user.mustChangePassword) {
            window.location.replace("change-password.html");
            return;
        }
        sessionUser = session.user;
        isOwner = session.user.role === "Owner";
        if (!isOwner && session.user.role !== "Employee") {
            window.location.replace("orders.html");
            return;
        }
        userRole.textContent = (session.user.fullName || session.user.username) + " · " + session.user.role;
        if (window.DanpotchNav && typeof window.DanpotchNav.applyRole === "function") {
            window.DanpotchNav.applyRole(session.user);
        }

        try {
            if (isOwner) {
                const data = await DanpotchAuth.request("api/users/index.php", "GET");
                employees = (data.users || []).filter(function (user) {
                    return user.role === "Employee" && user.status === "Active";
                });
            }
            await loadQueue();
        } catch (error) {
            handleError(error, null);
            if (orders.length === 0) summaryLine.textContent = "Unable to load production orders.";
        }
    })();
});
