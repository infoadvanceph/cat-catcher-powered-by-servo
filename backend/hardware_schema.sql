CREATE TABLE IF NOT EXISTS hardware_devices (
 device_id VARCHAR(64) PRIMARY KEY, token_hash CHAR(64) NOT NULL,
 paired_by VARCHAR(64) NOT NULL, run_id CHAR(32) DEFAULT NULL,
 last_seen DOUBLE DEFAULT NULL, status_json MEDIUMTEXT DEFAULT NULL,
 preview_jpeg MEDIUMBLOB DEFAULT NULL, preview_at DOUBLE DEFAULT NULL,
 last_pulse_request DOUBLE DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS hardware_commands (
 id CHAR(32) PRIMARY KEY, device_id VARCHAR(64) NOT NULL,
 request_id VARCHAR(64) NOT NULL, admin_id VARCHAR(64) NOT NULL,
 run_id CHAR(32) NOT NULL, action VARCHAR(32) NOT NULL,
 payload_json TEXT NOT NULL, state VARCHAR(20) NOT NULL,
 created_at DOUBLE NOT NULL, expires_at DOUBLE NOT NULL,
 result_json TEXT DEFAULT NULL,
 UNIQUE KEY uq_hw_request(device_id,admin_id,request_id),
 KEY idx_hw_commands(device_id,state,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS hardware_events (
 device_id VARCHAR(64) NOT NULL, event_id VARCHAR(64) NOT NULL,
 event_json TEXT NOT NULL, received_at DOUBLE NOT NULL,
 PRIMARY KEY(device_id,event_id), KEY idx_hw_events(device_id,received_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS hardware_uploads (
 device_id VARCHAR(64) NOT NULL, local_id CHAR(32) NOT NULL,
 capture_id CHAR(32) NOT NULL, received_at DOUBLE NOT NULL,
 PRIMARY KEY(device_id,local_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
