CREATE TABLE IF NOT EXISTS featherpanel_node_visibility_policies (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    subject_type ENUM('user', 'role') NOT NULL,
    subject_id VARCHAR(64) NOT NULL,
    node_type ENUM('wings', 'vm', 'web') NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY featherpanel_node_visibility_subject_unique (subject_type, subject_id, node_type),
    KEY featherpanel_node_visibility_subject_lookup (subject_type, subject_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS featherpanel_node_visibility_allowed_nodes (
    policy_id BIGINT UNSIGNED NOT NULL,
    node_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (policy_id, node_id),
    CONSTRAINT featherpanel_node_visibility_allowed_policy_fk
        FOREIGN KEY (policy_id) REFERENCES featherpanel_node_visibility_policies (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
