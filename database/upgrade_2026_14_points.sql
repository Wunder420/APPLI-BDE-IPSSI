USE bde_app;

CREATE TABLE IF NOT EXISTS point_adjustments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    changed_by BIGINT UNSIGNED NOT NULL,
    points_delta INT NOT NULL,
    reason VARCHAR(255) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_point_adjustments_user_time (user_id, created_at),
    CONSTRAINT fk_point_adjustments_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_point_adjustments_actor FOREIGN KEY (changed_by) REFERENCES users(id)
) ENGINE=InnoDB;