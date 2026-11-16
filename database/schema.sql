-- Danpotch Sportswear Order Management and Profit Estimation System
-- Phase 1 schema for MariaDB 10.4+
--
-- This file contains schema objects only. It intentionally contains no seed
-- prices, labor rates, material usage values, accounts, grants, or data imports.
-- Import into a new/empty database only after review. No DROP statements are used.

CREATE DATABASE IF NOT EXISTS danpotch_sportswear
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE danpotch_sportswear;

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET FOREIGN_KEY_CHECKS = 1;

-- ---------------------------------------------------------------------------
-- Accounts and internal customer records
-- ---------------------------------------------------------------------------

CREATE TABLE users (
    id VARCHAR(40) NOT NULL,
    full_name VARCHAR(80) NOT NULL,
    username VARCHAR(40) NOT NULL,
    password_hash VARCHAR(255) NULL,
    role ENUM('Owner', 'Employee') NOT NULL,
    status ENUM('Active', 'Inactive') NOT NULL DEFAULT 'Inactive',
    must_change_password BOOLEAN NOT NULL DEFAULT TRUE,
    last_login_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_users_username (username),
    CONSTRAINT chk_users_username CHECK (CHAR_LENGTH(TRIM(username)) >= 3),
    CONSTRAINT chk_users_name CHECK (CHAR_LENGTH(TRIM(full_name)) > 0),
    CONSTRAINT chk_users_active_password CHECK (
        status = 'Inactive' OR password_hash IS NOT NULL
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE customers (
    id VARCHAR(40) NOT NULL,
    name VARCHAR(120) NOT NULL,
    phone VARCHAR(40) NULL,
    email VARCHAR(190) NULL,
    team VARCHAR(160) NULL,
    address VARCHAR(255) NULL,
    notes TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_customers_name (name),
    KEY idx_customers_team (team),
    CONSTRAINT chk_customers_name CHECK (CHAR_LENGTH(TRIM(name)) > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Product pricing and the five capstone-defined per-piece cost components
-- ---------------------------------------------------------------------------

CREATE TABLE products (
    id VARCHAR(40) NOT NULL,
    name VARCHAR(120) NOT NULL,
    category VARCHAR(80) NOT NULL,
    selling_price DECIMAL(13,2) NOT NULL,
    shorts_cost DECIMAL(13,2) NOT NULL DEFAULT 0.00,
    upper_jersey_cost DECIMAL(13,2) NOT NULL DEFAULT 0.00,
    cutting_labor_rate DECIMAL(13,2) NOT NULL DEFAULT 0.00,
    heat_pressing_labor_rate DECIMAL(13,2) NOT NULL DEFAULT 0.00,
    printing_labor_rate DECIMAL(13,2) NOT NULL DEFAULT 0.00,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_products_active_name (is_active, name),
    CONSTRAINT chk_products_name CHECK (CHAR_LENGTH(TRIM(name)) > 0),
    CONSTRAINT chk_products_price CHECK (selling_price >= 0),
    CONSTRAINT chk_products_costs CHECK (
        shorts_cost >= 0
        AND upper_jersey_cost >= 0
        AND cutting_labor_rate >= 0
        AND heat_pressing_labor_rate >= 0
        AND printing_labor_rate >= 0
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Material master records. Quantity is changed with stock_movements in a
-- transaction during later implementation phases. Stock, thresholds, movements,
-- and usage rules share DECIMAL(18,6); deduction calculations round to 6 places.
-- ---------------------------------------------------------------------------

CREATE TABLE materials (
    id VARCHAR(40) NOT NULL,
    name VARCHAR(120) NOT NULL,
    category VARCHAR(80) NULL,
    quantity DECIMAL(18,6) NOT NULL DEFAULT 0.000000,
    unit VARCHAR(30) NOT NULL,
    unit_cost DECIMAL(13,2) NOT NULL DEFAULT 0.00,
    minimum_quantity DECIMAL(18,6) NOT NULL DEFAULT 0.000000,
    supplier VARCHAR(160) NULL,
    deleted_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_materials_active_name (deleted_at, name),
    KEY idx_materials_stock_alert (quantity, minimum_quantity),
    CONSTRAINT chk_materials_name CHECK (CHAR_LENGTH(TRIM(name)) > 0),
    CONSTRAINT chk_materials_unit CHECK (CHAR_LENGTH(TRIM(unit)) > 0),
    CONSTRAINT chk_materials_quantity CHECK (
        quantity >= 0 AND minimum_quantity >= 0 AND unit_cost >= 0
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Orders preserve agreed pricing and all cost snapshots. Estimated profit uses
-- only the five entered product/production components; no overhead expenses
-- table or deduction is part of this schema.
-- ---------------------------------------------------------------------------

CREATE TABLE orders (
    id VARCHAR(40) NOT NULL,
    customer_id VARCHAR(40) NOT NULL,
    product_id VARCHAR(40) NOT NULL,
    team VARCHAR(160) NULL,
    design_description TEXT NULL,
    size_breakdown VARCHAR(255) NULL,
    quantity INT UNSIGNED NOT NULL,
    unit_selling_price DECIMAL(13,2) NOT NULL,
    discount_type ENUM('NONE', 'PERCENTAGE', 'FIXED') NOT NULL DEFAULT 'NONE',
    discount_value DECIMAL(13,2) NOT NULL DEFAULT 0.00,
    discount_amount DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    gross_amount DECIMAL(15,2) NOT NULL,
    total_amount DECIMAL(15,2) NOT NULL,
    shorts_cost_snapshot DECIMAL(13,2) NOT NULL,
    upper_jersey_cost_snapshot DECIMAL(13,2) NOT NULL,
    cutting_labor_rate_snapshot DECIMAL(13,2) NOT NULL,
    heat_pressing_labor_rate_snapshot DECIMAL(13,2) NOT NULL,
    printing_labor_rate_snapshot DECIMAL(13,2) NOT NULL,
    estimated_production_cost DECIMAL(15,2) NOT NULL,
    estimated_profit DECIMAL(15,2) NOT NULL,
    order_date DATE NOT NULL,
    due_date DATE NOT NULL,
    notes TEXT NULL,
    order_status ENUM(
        'Pending',
        'Design Preparation',
        'Design Approved',
        'In Production',
        'Quality Checking',
        'Ready for Pickup',
        'Completed'
    ) NOT NULL DEFAULT 'Pending',
    lifecycle ENUM('active', 'archived', 'deleted') NOT NULL DEFAULT 'active',
    deleted_at DATETIME NULL,
    created_by VARCHAR(40) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_orders_customer (customer_id),
    KEY idx_orders_product (product_id),
    KEY idx_orders_deadline (lifecycle, order_status, due_date),
    KEY idx_orders_reporting (order_date, lifecycle),
    KEY idx_orders_created_by (created_by),
    CONSTRAINT fk_orders_customer FOREIGN KEY (customer_id)
        REFERENCES customers (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_orders_product FOREIGN KEY (product_id)
        REFERENCES products (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_orders_creator FOREIGN KEY (created_by)
        REFERENCES users (id) ON UPDATE RESTRICT ON DELETE SET NULL,
    CONSTRAINT chk_orders_quantity CHECK (quantity > 0),
    CONSTRAINT chk_orders_dates CHECK (due_date >= order_date),
    CONSTRAINT chk_orders_price CHECK (unit_selling_price >= 0),
    CONSTRAINT chk_orders_snapshots CHECK (
        shorts_cost_snapshot >= 0
        AND upper_jersey_cost_snapshot >= 0
        AND cutting_labor_rate_snapshot >= 0
        AND heat_pressing_labor_rate_snapshot >= 0
        AND printing_labor_rate_snapshot >= 0
    ),
    CONSTRAINT chk_orders_gross CHECK (
        gross_amount = ROUND(quantity * unit_selling_price, 2)
    ),
    CONSTRAINT chk_orders_discount CHECK (
        (
            discount_type = 'NONE'
            AND discount_value = 0
            AND discount_amount = 0
        )
        OR (
            discount_type = 'PERCENTAGE'
            AND discount_value BETWEEN 0 AND 100
            AND discount_amount = ROUND(gross_amount * discount_value / 100, 2)
        )
        OR (
            discount_type = 'FIXED'
            AND discount_value >= 0
            AND discount_value <= gross_amount
            AND discount_amount = discount_value
        )
    ),
    CONSTRAINT chk_orders_total CHECK (
        total_amount >= 0 AND total_amount = gross_amount - discount_amount
    ),
    CONSTRAINT chk_orders_estimated_cost CHECK (
        estimated_production_cost = ROUND(
            quantity * (
                shorts_cost_snapshot
                + upper_jersey_cost_snapshot
                + cutting_labor_rate_snapshot
                + heat_pressing_labor_rate_snapshot
                + printing_labor_rate_snapshot
            ),
            2
        )
    ),
    CONSTRAINT chk_orders_estimated_profit CHECK (
        estimated_profit = total_amount - estimated_production_cost
    ),
    CONSTRAINT chk_orders_lifecycle CHECK (
        (lifecycle = 'deleted' AND deleted_at IS NOT NULL)
        OR (lifecycle IN ('active', 'archived') AND deleted_at IS NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Manual payment records only; there is no gateway or online-payment data.

CREATE TABLE payments (
    id VARCHAR(40) NOT NULL,
    order_id VARCHAR(40) NOT NULL,
    payment_type ENUM('Down Payment', 'Additional Payment') NOT NULL DEFAULT 'Additional Payment',
    payment_date DATE NOT NULL,
    amount DECIMAL(13,2) NOT NULL,
    method VARCHAR(40) NOT NULL,
    reference_number VARCHAR(100) NULL,
    notes TEXT NULL,
    recorded_by VARCHAR(40) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_payments_order_date (order_id, payment_date),
    KEY idx_payments_reporting (payment_date),
    KEY idx_payments_recorder (recorded_by),
    CONSTRAINT fk_payments_order FOREIGN KEY (order_id)
        REFERENCES orders (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_payments_recorder FOREIGN KEY (recorded_by)
        REFERENCES users (id) ON UPDATE RESTRICT ON DELETE SET NULL,
    CONSTRAINT chk_payments_amount CHECK (amount > 0),
    CONSTRAINT chk_payments_method CHECK (CHAR_LENGTH(TRIM(method)) > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Employee requests never alter orders directly. Approval metadata and both
-- original and proposed values remain available as an audit trail.
-- PHP must later lock the order/request, allow one pending request per order,
-- verify an active Employee requester and active Owner reviewer, compare every
-- original snapshot with the order, calculate effective gross/discount/total and
-- estimated profit, reject fixed discounts above gross, and apply approval plus
-- audit writes atomically. Proposed amounts must never be trusted from clients.

CREATE TABLE order_price_adjustment_requests (
    id VARCHAR(40) NOT NULL,
    order_id VARCHAR(40) NOT NULL,
    requested_by VARCHAR(40) NOT NULL,
    original_unit_price DECIMAL(13,2) NOT NULL,
    original_quantity INT UNSIGNED NOT NULL,
    original_gross_amount DECIMAL(15,2) NOT NULL,
    original_estimated_production_cost DECIMAL(15,2) NOT NULL,
    proposed_unit_price DECIMAL(13,2) NULL,
    original_discount_type ENUM('NONE', 'PERCENTAGE', 'FIXED') NOT NULL,
    original_discount_value DECIMAL(13,2) NOT NULL,
    original_discount_amount DECIMAL(15,2) NOT NULL,
    original_total_amount DECIMAL(15,2) NOT NULL,
    proposed_discount_type ENUM('NONE', 'PERCENTAGE', 'FIXED') NULL,
    proposed_discount_value DECIMAL(13,2) NULL,
    proposed_discount_amount DECIMAL(15,2) NOT NULL,
    proposed_total_amount DECIMAL(15,2) NOT NULL,
    reason TEXT NOT NULL,
    status ENUM('Pending', 'Approved', 'Rejected') NOT NULL DEFAULT 'Pending',
    reviewed_by VARCHAR(40) NULL,
    reviewed_at DATETIME NULL,
    review_notes TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_price_requests_queue (status, created_at),
    KEY idx_price_requests_order (order_id, status),
    KEY idx_price_requests_requester (requested_by),
    KEY idx_price_requests_reviewer (reviewed_by),
    CONSTRAINT fk_price_requests_order FOREIGN KEY (order_id)
        REFERENCES orders (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_price_requests_requester FOREIGN KEY (requested_by)
        REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_price_requests_reviewer FOREIGN KEY (reviewed_by)
        REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT chk_price_requests_change CHECK (
        proposed_unit_price IS NOT NULL OR proposed_discount_type IS NOT NULL
    ),
    CONSTRAINT chk_price_requests_prices CHECK (
        original_unit_price >= 0
        AND (proposed_unit_price IS NULL OR proposed_unit_price >= 0)
    ),
    CONSTRAINT chk_price_requests_original_values CHECK (
        original_quantity > 0
        AND original_gross_amount = ROUND(original_quantity * original_unit_price, 2)
        AND original_estimated_production_cost >= 0
        AND original_total_amount >= 0
        AND original_total_amount = original_gross_amount - original_discount_amount
        AND (
            (
                original_discount_type = 'NONE'
                AND original_discount_value = 0
                AND original_discount_amount = 0
            )
            OR (
                original_discount_type = 'PERCENTAGE'
                AND original_discount_value BETWEEN 0 AND 100
                AND original_discount_amount = ROUND(
                    original_gross_amount * original_discount_value / 100,
                    2
                )
            )
            OR (
                original_discount_type = 'FIXED'
                AND original_discount_value >= 0
                AND original_discount_value <= original_gross_amount
                AND original_discount_amount = original_discount_value
            )
        )
    ),
    CONSTRAINT chk_price_requests_proposed_discount CHECK (
        (
            proposed_discount_type IS NULL
            AND proposed_discount_value IS NULL
        )
        OR (
            proposed_discount_type = 'NONE'
            AND proposed_discount_value = 0
            AND proposed_discount_amount = 0
        )
        OR (
            proposed_discount_type = 'PERCENTAGE'
            AND proposed_discount_value IS NOT NULL
            AND proposed_discount_value BETWEEN 0 AND 100
        )
        OR (
            proposed_discount_type = 'FIXED'
            AND proposed_discount_value IS NOT NULL
            AND proposed_discount_value >= 0
        )
    ),
    CONSTRAINT chk_price_requests_totals CHECK (
        proposed_discount_amount >= 0
        AND proposed_total_amount >= 0
    ),
    CONSTRAINT chk_price_requests_reason CHECK (CHAR_LENGTH(TRIM(reason)) > 0),
    CONSTRAINT chk_price_requests_review CHECK (
        (
            status = 'Pending'
            AND reviewed_by IS NULL
            AND reviewed_at IS NULL
        )
        OR (
            status IN ('Approved', 'Rejected')
            AND reviewed_by IS NOT NULL
            AND reviewed_at IS NOT NULL
        )
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Jersey line-ups and staff-recorded external customer confirmation.
-- PHP must also validate Unicode player-name characters, required sizes, bulk
-- duplicates, and exact lineup count versus the locked order quantity. Any
-- lineup or quantity change must reset lineup_reviews before printing approval.
-- ---------------------------------------------------------------------------

CREATE TABLE lineup_entries (
    id VARCHAR(40) NOT NULL,
    order_id VARCHAR(40) NOT NULL,
    player_name VARCHAR(60) NOT NULL,
    jersey_number VARCHAR(4) NOT NULL,
    jersey_number_normalized SMALLINT UNSIGNED NOT NULL,
    size ENUM('XS', 'S', 'M', 'L', 'XL', '2XL', '3XL') NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_lineup_order_number (order_id, jersey_number_normalized),
    KEY idx_lineup_order (order_id),
    CONSTRAINT fk_lineup_order FOREIGN KEY (order_id)
        REFERENCES orders (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT chk_lineup_player_name CHECK (CHAR_LENGTH(TRIM(player_name)) > 0),
    CONSTRAINT chk_lineup_jersey_number CHECK (
        jersey_number REGEXP '^[0-9]{1,4}$'
    ),
    CONSTRAINT chk_lineup_normalized_number CHECK (
        jersey_number_normalized = CAST(jersey_number AS UNSIGNED)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lineup_reviews (
    order_id VARCHAR(40) NOT NULL,
    validation_passed BOOLEAN NOT NULL DEFAULT FALSE,
    names_checked BOOLEAN NOT NULL DEFAULT FALSE,
    numbers_checked BOOLEAN NOT NULL DEFAULT FALSE,
    sizes_checked BOOLEAN NOT NULL DEFAULT FALSE,
    design_checked BOOLEAN NOT NULL DEFAULT FALSE,
    status ENUM('Draft', 'Validated', 'Customer Confirmed', 'Approved for Printing')
        NOT NULL DEFAULT 'Draft',
    customer_confirmed_by VARCHAR(40) NULL,
    customer_confirmed_at DATETIME NULL,
    approved_by VARCHAR(40) NULL,
    approved_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (order_id),
    KEY idx_lineup_reviews_confirmer (customer_confirmed_by),
    KEY idx_lineup_reviews_approver (approved_by),
    CONSTRAINT fk_lineup_reviews_order FOREIGN KEY (order_id)
        REFERENCES orders (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_lineup_reviews_confirmer FOREIGN KEY (customer_confirmed_by)
        REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_lineup_reviews_approver FOREIGN KEY (approved_by)
        REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT chk_lineup_reviews_validated CHECK (
        status NOT IN ('Validated', 'Customer Confirmed', 'Approved for Printing')
        OR validation_passed = TRUE
    ),
    CONSTRAINT chk_lineup_reviews_confirmation CHECK (
        status NOT IN ('Customer Confirmed', 'Approved for Printing')
        OR (
            customer_confirmed_by IS NOT NULL
            AND customer_confirmed_at IS NOT NULL
        )
    ),
    CONSTRAINT chk_lineup_reviews_approval CHECK (
        status <> 'Approved for Printing'
        OR (
            validation_passed = TRUE
            AND names_checked = TRUE
            AND numbers_checked = TRUE
            AND sizes_checked = TRUE
            AND design_checked = TRUE
            AND customer_confirmed_by IS NOT NULL
            AND customer_confirmed_at IS NOT NULL
            AND approved_by IS NOT NULL
            AND approved_at IS NOT NULL
        )
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Only the three paper-defined production tasks are tracked. Employee role
-- checks and assignment authorization will be enforced by PHP services.
-- ---------------------------------------------------------------------------

CREATE TABLE production_tasks (
    id VARCHAR(40) NOT NULL,
    order_id VARCHAR(40) NOT NULL,
    task_type ENUM('Printing', 'Cutting', 'Heat Pressing') NOT NULL,
    required_pieces INT UNSIGNED NOT NULL,
    status ENUM('Pending', 'In Progress', 'Completed') NOT NULL DEFAULT 'Pending',
    started_at DATETIME NULL,
    completed_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_production_task_order_type (order_id, task_type),
    KEY idx_production_tasks_queue (status, updated_at),
    CONSTRAINT fk_production_tasks_order FOREIGN KEY (order_id)
        REFERENCES orders (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT chk_production_tasks_pieces CHECK (required_pieces > 0),
    CONSTRAINT chk_production_tasks_completion CHECK (
        (
            status = 'Completed'
            AND completed_at IS NOT NULL
        )
        OR (
            status IN ('Pending', 'In Progress')
            AND completed_at IS NULL
        )
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE task_assignments (
    id VARCHAR(40) NOT NULL,
    production_task_id VARCHAR(40) NOT NULL,
    employee_id VARCHAR(40) NOT NULL,
    assigned_pieces INT UNSIGNED NULL,
    assigned_by VARCHAR(40) NOT NULL,
    assigned_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_task_assignment_employee (production_task_id, employee_id),
    KEY idx_task_assignments_employee (employee_id, production_task_id),
    KEY idx_task_assignments_owner (assigned_by),
    CONSTRAINT fk_task_assignments_task FOREIGN KEY (production_task_id)
        REFERENCES production_tasks (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_task_assignments_employee FOREIGN KEY (employee_id)
        REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_task_assignments_owner FOREIGN KEY (assigned_by)
        REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT chk_task_assignments_pieces CHECK (
        assigned_pieces IS NULL OR assigned_pieces > 0
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE labor_entries (
    id VARCHAR(40) NOT NULL,
    task_assignment_id VARCHAR(40) NOT NULL,
    pieces_completed INT UNSIGNED NOT NULL,
    labor_rate_snapshot DECIMAL(13,2) NOT NULL,
    labor_cost DECIMAL(15,2) NOT NULL,
    work_date DATE NOT NULL,
    notes TEXT NULL,
    recorded_by VARCHAR(40) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_labor_entries_assignment_date (task_assignment_id, work_date),
    KEY idx_labor_entries_recorder (recorded_by),
    KEY idx_labor_entries_work_date (work_date),
    CONSTRAINT fk_labor_entries_assignment FOREIGN KEY (task_assignment_id)
        REFERENCES task_assignments (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_labor_entries_recorder FOREIGN KEY (recorded_by)
        REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT chk_labor_entries_pieces CHECK (pieces_completed > 0),
    CONSTRAINT chk_labor_entries_rate CHECK (labor_rate_snapshot >= 0),
    CONSTRAINT chk_labor_entries_cost CHECK (
        labor_cost = ROUND(pieces_completed * labor_rate_snapshot, 2)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE rejects (
    id VARCHAR(40) NOT NULL,
    order_id VARCHAR(40) NOT NULL,
    production_task_id VARCHAR(40) NULL,
    reason TEXT NOT NULL,
    quantity INT UNSIGNED NOT NULL,
    status ENUM('Needs Redo', 'Completed') NOT NULL DEFAULT 'Needs Redo',
    reported_by VARCHAR(40) NOT NULL,
    reported_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_by VARCHAR(40) NULL,
    completed_at DATETIME NULL,
    resolution_notes TEXT NULL,
    PRIMARY KEY (id),
    KEY idx_rejects_todo (status, reported_at),
    KEY idx_rejects_order (order_id, status),
    KEY idx_rejects_task (production_task_id),
    KEY idx_rejects_reporter (reported_by),
    KEY idx_rejects_completer (completed_by),
    CONSTRAINT fk_rejects_order FOREIGN KEY (order_id)
        REFERENCES orders (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_rejects_task FOREIGN KEY (production_task_id)
        REFERENCES production_tasks (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_rejects_reporter FOREIGN KEY (reported_by)
        REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_rejects_completer FOREIGN KEY (completed_by)
        REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT chk_rejects_quantity CHECK (quantity > 0),
    CONSTRAINT chk_rejects_reason CHECK (CHAR_LENGTH(TRIM(reason)) > 0),
    CONSTRAINT chk_rejects_completion CHECK (
        (
            status = 'Needs Redo'
            AND completed_by IS NULL
            AND completed_at IS NULL
        )
        OR (
            status = 'Completed'
            AND completed_by IS NOT NULL
            AND completed_at IS NOT NULL
        )
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Owner-maintained usage rules and append-only stock movement audit records
-- ---------------------------------------------------------------------------

CREATE TABLE product_material_usage (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    product_id VARCHAR(40) NOT NULL,
    material_id VARCHAR(40) NOT NULL,
    production_task ENUM('Printing', 'Cutting', 'Heat Pressing') NOT NULL,
    quantity_per_piece DECIMAL(18,6) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_product_material_task (product_id, material_id, production_task),
    KEY idx_material_usage_material (material_id),
    CONSTRAINT fk_material_usage_product FOREIGN KEY (product_id)
        REFERENCES products (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_material_usage_material FOREIGN KEY (material_id)
        REFERENCES materials (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT chk_material_usage_quantity CHECK (quantity_per_piece > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE stock_movements (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    material_id VARCHAR(40) NOT NULL,
    order_id VARCHAR(40) NULL,
    production_task_id VARCHAR(40) NULL,
    reject_id VARCHAR(40) NULL,
    movement_type ENUM(
        'Stock In',
        'Stock Out',
        'Adjustment',
        'Production Deduction',
        'Redo Deduction'
    ) NOT NULL,
    quantity_delta DECIMAL(18,6) NOT NULL,
    quantity_after DECIMAL(18,6) NOT NULL,
    deduction_key VARCHAR(160) NULL,
    reason VARCHAR(255) NULL,
    recorded_by VARCHAR(40) NULL,
    occurred_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_stock_movement_deduction (deduction_key),
    KEY idx_stock_movements_material_time (material_id, occurred_at),
    KEY idx_stock_movements_order (order_id),
    KEY idx_stock_movements_task (production_task_id),
    KEY idx_stock_movements_reject (reject_id),
    KEY idx_stock_movements_recorder (recorded_by),
    CONSTRAINT fk_stock_movements_material FOREIGN KEY (material_id)
        REFERENCES materials (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_stock_movements_order FOREIGN KEY (order_id)
        REFERENCES orders (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_stock_movements_task FOREIGN KEY (production_task_id)
        REFERENCES production_tasks (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_stock_movements_reject FOREIGN KEY (reject_id)
        REFERENCES rejects (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_stock_movements_recorder FOREIGN KEY (recorded_by)
        REFERENCES users (id) ON UPDATE RESTRICT ON DELETE SET NULL,
    CONSTRAINT chk_stock_movements_delta CHECK (quantity_delta <> 0),
    CONSTRAINT chk_stock_movements_after CHECK (quantity_after >= 0),
    CONSTRAINT chk_stock_movements_direction CHECK (
        (movement_type = 'Stock In' AND quantity_delta > 0)
        OR (
            movement_type IN ('Stock Out', 'Production Deduction', 'Redo Deduction')
            AND quantity_delta < 0
        )
        OR movement_type = 'Adjustment'
    ),
    CONSTRAINT chk_stock_movements_deduction CHECK (
        movement_type NOT IN ('Production Deduction', 'Redo Deduction')
        OR (order_id IS NOT NULL AND deduction_key IS NOT NULL)
    ),
    CONSTRAINT chk_stock_movements_task CHECK (
        movement_type <> 'Production Deduction' OR production_task_id IS NOT NULL
    ),
    CONSTRAINT chk_stock_movements_reject CHECK (
        movement_type <> 'Redo Deduction' OR reject_id IS NOT NULL
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Business configuration, status history, audit records, and safe ID sequences
-- ---------------------------------------------------------------------------

CREATE TABLE settings (
    id TINYINT UNSIGNED NOT NULL,
    business_name VARCHAR(160) NOT NULL,
    contact VARCHAR(60) NULL,
    address VARCHAR(255) NULL,
    currency CHAR(3) NOT NULL DEFAULT 'PHP',
    default_order_status ENUM(
        'Pending',
        'Design Preparation',
        'Design Approved',
        'In Production',
        'Quality Checking',
        'Ready for Pickup',
        'Completed'
    ) NOT NULL DEFAULT 'Pending',
    urgent_threshold_days SMALLINT UNSIGNED NOT NULL DEFAULT 3,
    default_low_stock_threshold DECIMAL(18,6) NOT NULL DEFAULT 0.000000,
    timezone VARCHAR(64) NOT NULL DEFAULT 'Asia/Manila',
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    CONSTRAINT chk_settings_singleton CHECK (id = 1),
    CONSTRAINT chk_settings_business_name CHECK (CHAR_LENGTH(TRIM(business_name)) > 0),
    CONSTRAINT chk_settings_currency CHECK (currency = 'PHP'),
    CONSTRAINT chk_settings_threshold CHECK (default_low_stock_threshold >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE order_status_history (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id VARCHAR(40) NOT NULL,
    previous_status ENUM(
        'Pending',
        'Design Preparation',
        'Design Approved',
        'In Production',
        'Quality Checking',
        'Ready for Pickup',
        'Completed'
    ) NULL,
    new_status ENUM(
        'Pending',
        'Design Preparation',
        'Design Approved',
        'In Production',
        'Quality Checking',
        'Ready for Pickup',
        'Completed'
    ) NOT NULL,
    changed_by VARCHAR(40) NULL,
    notes VARCHAR(255) NULL,
    changed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_status_history_order_time (order_id, changed_at),
    KEY idx_status_history_user (changed_by),
    CONSTRAINT fk_status_history_order FOREIGN KEY (order_id)
        REFERENCES orders (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_status_history_user FOREIGN KEY (changed_by)
        REFERENCES users (id) ON UPDATE RESTRICT ON DELETE SET NULL,
    CONSTRAINT chk_status_history_change CHECK (
        previous_status IS NULL OR previous_status <> new_status
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE audit_log (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id VARCHAR(40) NULL,
    action VARCHAR(100) NOT NULL,
    entity_type VARCHAR(80) NOT NULL,
    entity_id VARCHAR(64) NULL,
    old_values LONGTEXT NULL,
    new_values LONGTEXT NULL,
    ip_address VARCHAR(45) NULL,
    user_agent VARCHAR(255) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_audit_log_entity (entity_type, entity_id, created_at),
    KEY idx_audit_log_user_time (user_id, created_at),
    KEY idx_audit_log_action (action, created_at),
    CONSTRAINT fk_audit_log_user FOREIGN KEY (user_id)
        REFERENCES users (id) ON UPDATE RESTRICT ON DELETE SET NULL,
    CONSTRAINT chk_audit_log_old_json CHECK (
        old_values IS NULL OR JSON_VALID(old_values)
    ),
    CONSTRAINT chk_audit_log_new_json CHECK (
        new_values IS NULL OR JSON_VALID(new_values)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE id_sequences (
    prefix VARCHAR(12) NOT NULL,
    next_value BIGINT UNSIGNED NOT NULL DEFAULT 1001,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (prefix),
    CONSTRAINT chk_id_sequences_value CHECK (next_value > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Read-only reporting support. Authorization is applied by future PHP APIs.
-- ---------------------------------------------------------------------------

CREATE SQL SECURITY INVOKER VIEW vw_order_financials AS
SELECT
    o.id AS order_id,
    o.lifecycle,
    o.order_status,
    o.order_date,
    o.due_date,
    o.quantity,
    o.gross_amount,
    o.discount_type,
    o.discount_value,
    o.discount_amount,
    o.total_amount AS estimated_revenue,
    o.estimated_production_cost,
    o.estimated_profit,
    COALESCE(p.payments_received, 0.00) AS payments_received,
    GREATEST(
        0.00,
        o.total_amount - COALESCE(p.payments_received, 0.00)
    ) AS remaining_balance,
    CASE
        WHEN COALESCE(p.payments_received, 0.00) = 0 THEN 'Unpaid'
        WHEN p.payments_received >= o.total_amount THEN 'Fully Paid'
        ELSE 'Partially Paid'
    END AS payment_status
FROM orders AS o
LEFT JOIN (
    SELECT order_id, SUM(amount) AS payments_received
    FROM payments
    GROUP BY order_id
) AS p ON p.order_id = o.id;

CREATE SQL SECURITY INVOKER VIEW vw_active_order_deadlines AS
SELECT
    o.id AS order_id,
    o.customer_id,
    c.name AS customer_name,
    o.team,
    o.product_id,
    pr.name AS product_name,
    o.quantity,
    o.order_status,
    o.due_date,
    DATEDIFF(o.due_date, CURDATE()) AS days_remaining,
    CASE
        WHEN o.due_date < CURDATE() THEN 'Overdue'
        WHEN DATEDIFF(o.due_date, CURDATE()) <= COALESCE(
            (SELECT s.urgent_threshold_days FROM settings AS s WHERE s.id = 1),
            3
        ) THEN 'Urgent'
        ELSE 'On Schedule'
    END AS deadline_priority
FROM orders AS o
INNER JOIN customers AS c ON c.id = o.customer_id
INNER JOIN products AS pr ON pr.id = o.product_id
WHERE o.lifecycle = 'active'
  AND o.order_status <> 'Completed';

CREATE SQL SECURITY INVOKER VIEW vw_labor_cost_summary AS
SELECT
    o.id AS order_id,
    pt.id AS production_task_id,
    pt.task_type,
    u.id AS employee_id,
    u.full_name AS employee_name,
    SUM(le.pieces_completed) AS pieces_completed,
    SUM(le.labor_cost) AS labor_cost
FROM labor_entries AS le
INNER JOIN task_assignments AS ta ON ta.id = le.task_assignment_id
INNER JOIN production_tasks AS pt ON pt.id = ta.production_task_id
INNER JOIN orders AS o ON o.id = pt.order_id
INNER JOIN users AS u ON u.id = ta.employee_id
GROUP BY
    o.id,
    pt.id,
    pt.task_type,
    u.id,
    u.full_name;
