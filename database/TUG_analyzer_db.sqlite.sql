PRAGMA foreign_keys = ON;

BEGIN;

CREATE TABLE Users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    login TEXT NOT NULL UNIQUE CHECK (length(login) <= 100),
    password_hash TEXT NOT NULL CHECK (length(password_hash) <= 255),
    role TEXT NOT NULL DEFAULT 'user' CHECK (role IN ('user', 'admin')),
    created_at TEXT NOT NULL
);

CREATE TABLE TUG (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL REFERENCES Users (id),
    attempt_no INTEGER NOT NULL,
    status TEXT NOT NULL DEFAULT 'uploaded'
        CHECK (status IN ('uploaded', 'processing', 'completed', 'failed')),
    source_file_name TEXT NOT NULL CHECK (length(source_file_name) <= 255),
    source_file_path TEXT CHECK (length(source_file_path) <= 500),
    model_version TEXT CHECK (length(model_version) <= 100),
    total_duration_secs REAL,
    error_message TEXT,
    created_at TEXT NOT NULL,
    completed_at TEXT
);

CREATE TABLE TUG_Phases (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    tug_id INTEGER NOT NULL REFERENCES TUG (id),
    phase_order INTEGER NOT NULL,
    phase_name TEXT NOT NULL CHECK (length(phase_name) <= 100),
    start_secs REAL NOT NULL,
    end_secs REAL NOT NULL,
    duration_secs REAL NOT NULL
);

CREATE TABLE TUG_Stats (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    tug_id INTEGER NOT NULL UNIQUE REFERENCES TUG (id),
    linear_mean REAL,
    linear_q1 REAL,
    linear_q2 REAL,
    linear_q3 REAL,
    linear_std REAL,
    linear_cv REAL,
    linear_peak REAL,
    angular_mean REAL,
    angular_q1 REAL,
    angular_q2 REAL,
    angular_q3 REAL,
    angular_std REAL,
    angular_cv REAL,
    angular_peak REAL,
    calculated_at TEXT NOT NULL
);

CREATE UNIQUE INDEX TUG_index_0 ON TUG (user_id, attempt_no);
CREATE INDEX TUG_index_1 ON TUG (user_id, created_at);
CREATE INDEX TUG_index_2 ON TUG (status);
CREATE UNIQUE INDEX TUG_Phases_index_3 ON TUG_Phases (tug_id, phase_order);


COMMIT;
