-- Embroidery Bonus Management System — schema version 1
--
-- Conventions (docs/business-rules.md):
--   * Dates          TEXT 'YYYY-MM-DD'; timestamps TEXT 'YYYY-MM-DD HH:MM:SS' (local time).
--   * Points         INTEGER hundredths, columns ending in X100   (200.50 pts -> 20050)   [D9]
--   * Money (PKR)    INTEGER paisa,      columns ending in Paisa  (Rs. 200.50 -> 20050)  [D9]
--   * Stitch ranges  inclusive both ends [D2]; bonus slabs Min inclusive / Max EXCLUSIVE [D1]
--   * Uses only features available in old SQLite builds shipped with XP-era
--     System.Data.SQLite (no STRICT, RETURNING, generated columns, UPSERT).
--   * The application must run  PRAGMA foreign_keys = ON;  on every connection.
--
-- Business rules are also enforced here by triggers, so they hold even if a UI check is bypassed.
--
-- Migration scripts must NOT contain BEGIN/COMMIT: SchemaMigrator runs each script inside its own
-- transaction and records the SchemaMigrations row itself.

CREATE TABLE SchemaMigrations (
    Version     INTEGER PRIMARY KEY,
    Description TEXT    NOT NULL,
    AppliedAt   TEXT    NOT NULL
);

CREATE TABLE AppSettings (
    Key   TEXT PRIMARY KEY,
    Value TEXT
);

-- ---------------------------------------------------------------- master data

CREATE TABLE Employees (
    Id        INTEGER PRIMARY KEY AUTOINCREMENT,
    Name      TEXT    NOT NULL CHECK (length(trim(Name)) > 0),
    Code      TEXT,
    IsActive  INTEGER NOT NULL DEFAULT 1 CHECK (IsActive IN (0, 1)),
    Notes     TEXT,
    CreatedAt TEXT    NOT NULL,
    UpdatedAt TEXT    NOT NULL
);
CREATE UNIQUE INDEX UX_Employees_Code ON Employees (Code COLLATE NOCASE) WHERE Code IS NOT NULL AND Code <> '';

CREATE TABLE LtJobs (
    Id               INTEGER PRIMARY KEY AUTOINCREMENT,
    LtNumber         TEXT    NOT NULL CHECK (length(trim(LtNumber)) > 0),
    Description      TEXT,
    TotalPieces      INTEGER NOT NULL CHECK (TotalPieces > 0),
    StitchesPerPiece INTEGER NOT NULL CHECK (StitchesPerPiece > 0),
    Status           TEXT    NOT NULL DEFAULT 'Active' CHECK (Status IN ('Active', 'Closed')),
    Notes            TEXT,
    CreatedAt        TEXT    NOT NULL,
    UpdatedAt        TEXT    NOT NULL
);
CREATE UNIQUE INDEX UX_LtJobs_LtNumber ON LtJobs (LtNumber COLLATE NOCASE);

-- ---------------------------------------------------------------- configurable rules

CREATE TABLE StitchRateRules (
    Id                 INTEGER PRIMARY KEY AUTOINCREMENT,
    Name               TEXT    NOT NULL,
    MinStitches        INTEGER NOT NULL CHECK (MinStitches >= 0),
    MaxStitches        INTEGER          CHECK (MaxStitches IS NULL OR MaxStitches >= MinStitches),
    PointsPerPieceX100 INTEGER NOT NULL CHECK (PointsPerPieceX100 >= 0),
    EffectiveFrom      TEXT    NOT NULL,
    EffectiveTo        TEXT             CHECK (EffectiveTo IS NULL OR EffectiveTo >= EffectiveFrom),
    IsActive           INTEGER NOT NULL DEFAULT 1 CHECK (IsActive IN (0, 1)),
    CreatedAt          TEXT    NOT NULL,
    UpdatedAt          TEXT    NOT NULL
);

CREATE TABLE BonusRules (
    Id            INTEGER PRIMARY KEY AUTOINCREMENT,
    MinPointsX100 INTEGER NOT NULL CHECK (MinPointsX100 >= 0),
    MaxPointsX100 INTEGER          CHECK (MaxPointsX100 IS NULL OR MaxPointsX100 > MinPointsX100),  -- exclusive
    BonusPaisa    INTEGER NOT NULL CHECK (BonusPaisa >= 0),
    EffectiveFrom TEXT    NOT NULL,
    EffectiveTo   TEXT             CHECK (EffectiveTo IS NULL OR EffectiveTo >= EffectiveFrom),
    IsActive      INTEGER NOT NULL DEFAULT 1 CHECK (IsActive IN (0, 1)),
    Notes         TEXT,
    CreatedAt     TEXT    NOT NULL,
    UpdatedAt     TEXT    NOT NULL
);

-- Overlap protection (the application validates first with friendly messages; these are the safety net).
CREATE TRIGGER TR_StitchRateRules_NoOverlap_Ins BEFORE INSERT ON StitchRateRules
WHEN NEW.IsActive = 1 AND EXISTS (
    SELECT 1 FROM StitchRateRules o
    WHERE o.IsActive = 1
      AND NEW.MinStitches <= COALESCE(o.MaxStitches, 2147483647)
      AND o.MinStitches   <= COALESCE(NEW.MaxStitches, 2147483647)
      AND NEW.EffectiveFrom <= COALESCE(o.EffectiveTo, '9999-12-31')
      AND o.EffectiveFrom   <= COALESCE(NEW.EffectiveTo, '9999-12-31'))
BEGIN SELECT RAISE(ABORT, 'Stitch rate range overlaps an existing active range for the same dates.'); END;

CREATE TRIGGER TR_StitchRateRules_NoOverlap_Upd BEFORE UPDATE ON StitchRateRules
WHEN NEW.IsActive = 1 AND EXISTS (
    SELECT 1 FROM StitchRateRules o
    WHERE o.IsActive = 1 AND o.Id <> NEW.Id
      AND NEW.MinStitches <= COALESCE(o.MaxStitches, 2147483647)
      AND o.MinStitches   <= COALESCE(NEW.MaxStitches, 2147483647)
      AND NEW.EffectiveFrom <= COALESCE(o.EffectiveTo, '9999-12-31')
      AND o.EffectiveFrom   <= COALESCE(NEW.EffectiveTo, '9999-12-31'))
BEGIN SELECT RAISE(ABORT, 'Stitch rate range overlaps an existing active range for the same dates.'); END;

CREATE TRIGGER TR_BonusRules_NoOverlap_Ins BEFORE INSERT ON BonusRules
WHEN NEW.IsActive = 1 AND EXISTS (
    SELECT 1 FROM BonusRules o
    WHERE o.IsActive = 1
      AND NEW.MinPointsX100 < COALESCE(o.MaxPointsX100, 9223372036854775807)
      AND o.MinPointsX100   < COALESCE(NEW.MaxPointsX100, 9223372036854775807)
      AND NEW.EffectiveFrom <= COALESCE(o.EffectiveTo, '9999-12-31')
      AND o.EffectiveFrom   <= COALESCE(NEW.EffectiveTo, '9999-12-31'))
BEGIN SELECT RAISE(ABORT, 'Bonus slab overlaps an existing active slab for the same dates.'); END;

CREATE TRIGGER TR_BonusRules_NoOverlap_Upd BEFORE UPDATE ON BonusRules
WHEN NEW.IsActive = 1 AND EXISTS (
    SELECT 1 FROM BonusRules o
    WHERE o.IsActive = 1 AND o.Id <> NEW.Id
      AND NEW.MinPointsX100 < COALESCE(o.MaxPointsX100, 9223372036854775807)
      AND o.MinPointsX100   < COALESCE(NEW.MaxPointsX100, 9223372036854775807)
      AND NEW.EffectiveFrom <= COALESCE(o.EffectiveTo, '9999-12-31')
      AND o.EffectiveFrom   <= COALESCE(NEW.EffectiveTo, '9999-12-31'))
BEGIN SELECT RAISE(ABORT, 'Bonus slab overlaps an existing active slab for the same dates.'); END;

-- Change history is written by triggers so no code path can skip it.
CREATE TABLE RateRuleChangeHistory (
    Id        INTEGER PRIMARY KEY AUTOINCREMENT,
    RuleId    INTEGER NOT NULL,
    Action    TEXT    NOT NULL CHECK (Action IN ('Created', 'Changed')),
    OldValues TEXT,
    NewValues TEXT    NOT NULL,
    ChangedAt TEXT    NOT NULL DEFAULT (datetime('now', 'localtime'))
);

CREATE TABLE BonusRuleChangeHistory (
    Id        INTEGER PRIMARY KEY AUTOINCREMENT,
    RuleId    INTEGER NOT NULL,
    Action    TEXT    NOT NULL CHECK (Action IN ('Created', 'Changed')),
    OldValues TEXT,
    NewValues TEXT    NOT NULL,
    ChangedAt TEXT    NOT NULL DEFAULT (datetime('now', 'localtime'))
);

CREATE TRIGGER TR_StitchRateRules_History_Ins AFTER INSERT ON StitchRateRules
BEGIN
    INSERT INTO RateRuleChangeHistory (RuleId, Action, NewValues) VALUES (NEW.Id, 'Created',
        'name=' || NEW.Name || '; stitches=' || NEW.MinStitches || '-' || COALESCE(NEW.MaxStitches, 'up') ||
        '; ppp_x100=' || NEW.PointsPerPieceX100 || '; from=' || NEW.EffectiveFrom ||
        '; to=' || COALESCE(NEW.EffectiveTo, 'open') || '; active=' || NEW.IsActive);
END;

CREATE TRIGGER TR_StitchRateRules_History_Upd AFTER UPDATE ON StitchRateRules
BEGIN
    INSERT INTO RateRuleChangeHistory (RuleId, Action, OldValues, NewValues) VALUES (NEW.Id, 'Changed',
        'name=' || OLD.Name || '; stitches=' || OLD.MinStitches || '-' || COALESCE(OLD.MaxStitches, 'up') ||
        '; ppp_x100=' || OLD.PointsPerPieceX100 || '; from=' || OLD.EffectiveFrom ||
        '; to=' || COALESCE(OLD.EffectiveTo, 'open') || '; active=' || OLD.IsActive,
        'name=' || NEW.Name || '; stitches=' || NEW.MinStitches || '-' || COALESCE(NEW.MaxStitches, 'up') ||
        '; ppp_x100=' || NEW.PointsPerPieceX100 || '; from=' || NEW.EffectiveFrom ||
        '; to=' || COALESCE(NEW.EffectiveTo, 'open') || '; active=' || NEW.IsActive);
END;

CREATE TRIGGER TR_BonusRules_History_Ins AFTER INSERT ON BonusRules
BEGIN
    INSERT INTO BonusRuleChangeHistory (RuleId, Action, NewValues) VALUES (NEW.Id, 'Created',
        'points_x100=' || NEW.MinPointsX100 || '-<' || COALESCE(NEW.MaxPointsX100, 'up') ||
        '; bonus_paisa=' || NEW.BonusPaisa || '; from=' || NEW.EffectiveFrom ||
        '; to=' || COALESCE(NEW.EffectiveTo, 'open') || '; active=' || NEW.IsActive);
END;

CREATE TRIGGER TR_BonusRules_History_Upd AFTER UPDATE ON BonusRules
BEGIN
    INSERT INTO BonusRuleChangeHistory (RuleId, Action, OldValues, NewValues) VALUES (NEW.Id, 'Changed',
        'points_x100=' || OLD.MinPointsX100 || '-<' || COALESCE(OLD.MaxPointsX100, 'up') ||
        '; bonus_paisa=' || OLD.BonusPaisa || '; from=' || OLD.EffectiveFrom ||
        '; to=' || COALESCE(OLD.EffectiveTo, 'open') || '; active=' || OLD.IsActive,
        'points_x100=' || NEW.MinPointsX100 || '-<' || COALESCE(NEW.MaxPointsX100, 'up') ||
        '; bonus_paisa=' || NEW.BonusPaisa || '; from=' || NEW.EffectiveFrom ||
        '; to=' || COALESCE(NEW.EffectiveTo, 'open') || '; active=' || NEW.IsActive);
END;

CREATE TRIGGER TR_StitchRateRules_NoDelete BEFORE DELETE ON StitchRateRules
BEGIN SELECT RAISE(ABORT, 'Stitch rate rules cannot be deleted. Deactivate the rule or set an end date instead.'); END;

CREATE TRIGGER TR_BonusRules_NoDelete BEFORE DELETE ON BonusRules
BEGIN SELECT RAISE(ABORT, 'Bonus slabs cannot be deleted. Deactivate the slab or set an end date instead.'); END;

-- Puffy Points setting (spec §7A, rule D11): append-only; the current value is the latest row.
-- No row = not configured, so a ticked "Puffy Used" row is a validation error (D12).
CREATE TABLE PuffyPointsHistory (
    Id              INTEGER PRIMARY KEY AUTOINCREMENT,
    PuffyPointsX100 INTEGER NOT NULL CHECK (PuffyPointsX100 >= 0),
    ChangedAt       TEXT    NOT NULL DEFAULT (datetime('now', 'localtime')),
    Notes           TEXT
);

CREATE TRIGGER TR_PuffyPointsHistory_NoUpdate BEFORE UPDATE ON PuffyPointsHistory
BEGIN SELECT RAISE(ABORT, 'Puffy points history cannot be changed. Enter a new value instead.'); END;

CREATE TRIGGER TR_PuffyPointsHistory_NoDelete BEFORE DELETE ON PuffyPointsHistory
BEGIN SELECT RAISE(ABORT, 'Puffy points history cannot be deleted.'); END;

-- ---------------------------------------------------------------- daily records

-- One row per employee per date. "Not recorded" = no row (never stored as Absent) [D7].
-- Status Draft -> Finalized -> (Reopen) Draft -> Finalized ...
CREATE TABLE DailyBonusRecords (
    Id               INTEGER PRIMARY KEY AUTOINCREMENT,
    EmployeeId       INTEGER NOT NULL REFERENCES Employees (Id) ON DELETE RESTRICT,
    WorkDate         TEXT    NOT NULL,
    Attendance       TEXT    NOT NULL CHECK (Attendance IN ('Present', 'Absent')),
    Status           TEXT    NOT NULL DEFAULT 'Draft' CHECK (Status IN ('Draft', 'Finalized')),
    CorrectionCount  INTEGER NOT NULL DEFAULT 0,      -- number of times reopened after finalization
    CreatedAt        TEXT    NOT NULL,
    UpdatedAt        TEXT    NOT NULL,
    UNIQUE (EmployeeId, WorkDate)
);
CREATE INDEX IX_DailyBonusRecords_WorkDate ON DailyBonusRecords (WorkDate);

CREATE TABLE DailyWorkEntries (
    Id                  INTEGER PRIMARY KEY AUTOINCREMENT,
    DailyBonusRecordId  INTEGER NOT NULL REFERENCES DailyBonusRecords (Id) ON DELETE RESTRICT,
    LtJobId             INTEGER NOT NULL REFERENCES LtJobs (Id) ON DELETE RESTRICT,
    Pieces              INTEGER NOT NULL CHECK (Pieces > 0),
    PuffyUsed           INTEGER NOT NULL DEFAULT 0 CHECK (PuffyUsed IN (0, 1)),   -- spec §7A
    CreatedAt           TEXT    NOT NULL,
    UpdatedAt           TEXT    NOT NULL
);
CREATE INDEX IX_DailyWorkEntries_Record ON DailyWorkEntries (DailyBonusRecordId);
CREATE INDEX IX_DailyWorkEntries_Lt     ON DailyWorkEntries (LtJobId);

-- Over-allocation guard: completed pieces may never exceed TotalPieces.
CREATE TRIGGER TR_Work_NoOverallocation_Ins BEFORE INSERT ON DailyWorkEntries
WHEN (SELECT COALESCE(SUM(Pieces), 0) FROM DailyWorkEntries WHERE LtJobId = NEW.LtJobId) + NEW.Pieces
   > (SELECT TotalPieces FROM LtJobs WHERE Id = NEW.LtJobId)
BEGIN SELECT RAISE(ABORT, 'Quantity exceeds the remaining pieces for this LT.'); END;

CREATE TRIGGER TR_Work_NoOverallocation_Upd BEFORE UPDATE OF Pieces, LtJobId ON DailyWorkEntries
WHEN (SELECT COALESCE(SUM(Pieces), 0) FROM DailyWorkEntries WHERE LtJobId = NEW.LtJobId AND Id <> OLD.Id) + NEW.Pieces
   > (SELECT TotalPieces FROM LtJobs WHERE Id = NEW.LtJobId)
BEGIN SELECT RAISE(ABORT, 'Quantity exceeds the remaining pieces for this LT.'); END;

CREATE TRIGGER TR_LtJobs_TotalNotBelowCompleted BEFORE UPDATE OF TotalPieces ON LtJobs
WHEN NEW.TotalPieces < (SELECT COALESCE(SUM(Pieces), 0) FROM DailyWorkEntries WHERE LtJobId = NEW.Id)
BEGIN SELECT RAISE(ABORT, 'Total pieces cannot be less than the pieces already completed for this LT.'); END;

-- New work only on Active LTs (existing entries on a later-closed LT stay valid).
CREATE TRIGGER TR_Work_LtMustBeActive_Ins BEFORE INSERT ON DailyWorkEntries
WHEN (SELECT Status FROM LtJobs WHERE Id = NEW.LtJobId) IS NOT 'Active'
BEGIN SELECT RAISE(ABORT, 'This LT does not exist or is closed. Reopen it before adding work.'); END;

-- Work rows only for Present employees [D5]. Changing a record to Absent while it has rows is blocked too.
CREATE TRIGGER TR_Work_EmployeeMustBePresent_Ins BEFORE INSERT ON DailyWorkEntries
WHEN (SELECT Attendance FROM DailyBonusRecords WHERE Id = NEW.DailyBonusRecordId) IS NOT 'Present'
BEGIN SELECT RAISE(ABORT, 'Work rows can only be added for an employee marked Present.'); END;

CREATE TRIGGER TR_Daily_AbsentWithRows BEFORE UPDATE OF Attendance ON DailyBonusRecords
WHEN NEW.Attendance = 'Absent' AND EXISTS (SELECT 1 FROM DailyWorkEntries WHERE DailyBonusRecordId = NEW.Id)
BEGIN SELECT RAISE(ABORT, 'Remove this employee''s work rows before marking them Absent.'); END;

-- Finalized days are locked against ordinary editing.
CREATE TRIGGER TR_Work_Locked_Ins BEFORE INSERT ON DailyWorkEntries
WHEN (SELECT Status FROM DailyBonusRecords WHERE Id = NEW.DailyBonusRecordId) = 'Finalized'
BEGIN SELECT RAISE(ABORT, 'This day is finalized. Reopen it through the correction workflow first.'); END;

CREATE TRIGGER TR_Work_Locked_Upd BEFORE UPDATE ON DailyWorkEntries
WHEN (SELECT Status FROM DailyBonusRecords WHERE Id = OLD.DailyBonusRecordId) = 'Finalized'
  OR (SELECT Status FROM DailyBonusRecords WHERE Id = NEW.DailyBonusRecordId) = 'Finalized'
BEGIN SELECT RAISE(ABORT, 'This day is finalized. Reopen it through the correction workflow first.'); END;

CREATE TRIGGER TR_Work_Locked_Del BEFORE DELETE ON DailyWorkEntries
WHEN (SELECT Status FROM DailyBonusRecords WHERE Id = OLD.DailyBonusRecordId) = 'Finalized'
BEGIN SELECT RAISE(ABORT, 'This day is finalized. Reopen it through the correction workflow first.'); END;

CREATE TRIGGER TR_Daily_Locked_Upd BEFORE UPDATE OF Attendance, EmployeeId, WorkDate ON DailyBonusRecords
WHEN OLD.Status = 'Finalized'
BEGIN SELECT RAISE(ABORT, 'This day is finalized. Reopen it through the correction workflow first.'); END;

CREATE TRIGGER TR_Daily_NoDeleteFinalized BEFORE DELETE ON DailyBonusRecords
WHEN OLD.Status = 'Finalized' OR OLD.CorrectionCount > 0
BEGIN SELECT RAISE(ABORT, 'A day that has been finalized cannot be deleted.'); END;

-- Reopening must be recorded in AuditLog in the same transaction (enforced in the data layer)
-- and must increment CorrectionCount.
CREATE TRIGGER TR_Daily_ReopenCountsCorrection BEFORE UPDATE OF Status ON DailyBonusRecords
WHEN OLD.Status = 'Finalized' AND NEW.Status = 'Draft' AND NEW.CorrectionCount <> OLD.CorrectionCount + 1
BEGIN SELECT RAISE(ABORT, 'Reopening a finalized day must go through the correction workflow.'); END;

-- ---------------------------------------------------------------- immutable finalization snapshots

-- One row per finalization of an employee-day. A correction supersedes it with a NEW row; old rows stay.
CREATE TABLE DailyBonusSnapshots (
    Id                  INTEGER PRIMARY KEY AUTOINCREMENT,
    DailyBonusRecordId  INTEGER NOT NULL REFERENCES DailyBonusRecords (Id) ON DELETE RESTRICT,
    Version             INTEGER NOT NULL,             -- 1 = first finalization, 2+ = corrections
    EmployeeId          INTEGER NOT NULL,
    EmployeeName        TEXT    NOT NULL,             -- name at time of finalization
    WorkDate            TEXT    NOT NULL,
    Attendance          TEXT    NOT NULL,
    TotalPieces         INTEGER NOT NULL,
    TotalPointsX100     INTEGER NOT NULL,
    BonusRuleId         INTEGER,                      -- NULL only when Absent [D5]
    BonusMinPointsX100  INTEGER,
    BonusMaxPointsX100  INTEGER,
    BonusPaisa          INTEGER NOT NULL CHECK (BonusPaisa >= 0),
    FormulaVersion      TEXT    NOT NULL,
    FinalizedAt         TEXT    NOT NULL,
    IsCorrection        INTEGER NOT NULL DEFAULT 0 CHECK (IsCorrection IN (0, 1)),
    Superseded          INTEGER NOT NULL DEFAULT 0 CHECK (Superseded IN (0, 1)),
    SupersededAt        TEXT,
    UNIQUE (DailyBonusRecordId, Version)
);
CREATE UNIQUE INDEX UX_DailyBonusSnapshots_Current ON DailyBonusSnapshots (DailyBonusRecordId) WHERE Superseded = 0;
CREATE INDEX IX_DailyBonusSnapshots_Date ON DailyBonusSnapshots (WorkDate, EmployeeId);

CREATE TABLE FinalizedWorkSnapshots (
    Id                    INTEGER PRIMARY KEY AUTOINCREMENT,
    DailyBonusSnapshotId  INTEGER NOT NULL REFERENCES DailyBonusSnapshots (Id) ON DELETE RESTRICT,
    WorkEntryId           INTEGER NOT NULL,
    EmployeeId            INTEGER NOT NULL,
    EmployeeName          TEXT    NOT NULL,
    WorkDate              TEXT    NOT NULL,
    LtJobId               INTEGER NOT NULL,
    LtNumber              TEXT    NOT NULL,
    StitchesPerPiece      INTEGER NOT NULL,
    Pieces                INTEGER NOT NULL,
    RateRuleId            INTEGER NOT NULL,
    RateMinStitches       INTEGER NOT NULL,
    RateMaxStitches       INTEGER,
    StitchRateX100        INTEGER NOT NULL CHECK (StitchRateX100 >= 0),
    PuffyUsed             INTEGER NOT NULL CHECK (PuffyUsed IN (0, 1)),
    PuffyPointsX100       INTEGER NOT NULL CHECK (PuffyPointsX100 >= 0),   -- value applied; 0 when unchecked
    FinalRateX100         INTEGER NOT NULL,
    RowPointsX100         INTEGER NOT NULL,
    FormulaVersion        TEXT    NOT NULL,
    FinalizedAt           TEXT    NOT NULL,
    CHECK (PuffyUsed = 1 OR PuffyPointsX100 = 0),
    CHECK (FinalRateX100 = StitchRateX100 + PuffyPointsX100),
    CHECK (RowPointsX100 = FinalRateX100 * Pieces)
);
CREATE INDEX IX_FinalizedWorkSnapshots_Parent ON FinalizedWorkSnapshots (DailyBonusSnapshotId);
CREATE INDEX IX_FinalizedWorkSnapshots_Lt     ON FinalizedWorkSnapshots (LtJobId);

-- Snapshots are write-once. The only permitted change is marking a bonus snapshot superseded (0 -> 1).
CREATE TRIGGER TR_WorkSnap_NoUpdate BEFORE UPDATE ON FinalizedWorkSnapshots
BEGIN SELECT RAISE(ABORT, 'Finalized work snapshots cannot be changed.'); END;

CREATE TRIGGER TR_WorkSnap_NoDelete BEFORE DELETE ON FinalizedWorkSnapshots
BEGIN SELECT RAISE(ABORT, 'Finalized work snapshots cannot be deleted.'); END;

CREATE TRIGGER TR_BonusSnap_NoValueUpdate BEFORE UPDATE OF
    DailyBonusRecordId, Version, EmployeeId, EmployeeName, WorkDate, Attendance, TotalPieces, TotalPointsX100,
    BonusRuleId, BonusMinPointsX100, BonusMaxPointsX100, BonusPaisa, FormulaVersion, FinalizedAt, IsCorrection
    ON DailyBonusSnapshots
BEGIN SELECT RAISE(ABORT, 'Finalized bonus snapshots cannot be changed.'); END;

CREATE TRIGGER TR_BonusSnap_SupersedeOnce BEFORE UPDATE OF Superseded ON DailyBonusSnapshots
WHEN NOT (OLD.Superseded = 0 AND NEW.Superseded = 1)
BEGIN SELECT RAISE(ABORT, 'A superseded snapshot cannot be restored or changed.'); END;

CREATE TRIGGER TR_BonusSnap_NoDelete BEFORE DELETE ON DailyBonusSnapshots
BEGIN SELECT RAISE(ABORT, 'Finalized bonus snapshots cannot be deleted.'); END;

-- ---------------------------------------------------------------- weekly payments

-- Each payment is its own row; earned amounts are always computed from current (non-superseded) snapshots.
CREATE TABLE WeeklyPayments (
    Id          INTEGER PRIMARY KEY AUTOINCREMENT,
    EmployeeId  INTEGER NOT NULL REFERENCES Employees (Id) ON DELETE RESTRICT,
    WeekStart   TEXT    NOT NULL CHECK (strftime('%w', WeekStart) = '6'),   -- the Saturday that starts the period
    AmountPaisa INTEGER NOT NULL CHECK (AmountPaisa > 0),
    PaymentDate TEXT    NOT NULL,                -- actual date paid (usually the following Saturday)
    Reference   TEXT,
    Notes       TEXT,
    CreatedAt   TEXT    NOT NULL
);
CREATE INDEX IX_WeeklyPayments_EmpWeek ON WeeklyPayments (EmployeeId, WeekStart);

CREATE TRIGGER TR_WeeklyPayments_NoUpdate BEFORE UPDATE ON WeeklyPayments
BEGIN SELECT RAISE(ABORT, 'Payments cannot be edited. Record a correction instead.'); END;

CREATE TRIGGER TR_WeeklyPayments_NoDelete BEFORE DELETE ON WeeklyPayments
BEGIN SELECT RAISE(ABORT, 'Payments cannot be deleted.'); END;

-- ---------------------------------------------------------------- audit and backup history

CREATE TABLE AuditLog (
    Id         INTEGER PRIMARY KEY AUTOINCREMENT,
    OccurredAt TEXT    NOT NULL DEFAULT (datetime('now', 'localtime')),
    Action     TEXT    NOT NULL,     -- e.g. Finalize, Reopen, Refinalize, RecordPayment, Restore, Migrate
    EntityType TEXT    NOT NULL,
    EntityId   INTEGER,
    Details    TEXT,
    Reason     TEXT                  -- required for Reopen (enforced below)
);

CREATE TRIGGER TR_AuditLog_ReopenNeedsReason BEFORE INSERT ON AuditLog
WHEN NEW.Action = 'Reopen' AND (NEW.Reason IS NULL OR length(trim(NEW.Reason)) = 0)
BEGIN SELECT RAISE(ABORT, 'A reason is required to reopen a finalized day.'); END;

CREATE TRIGGER TR_AuditLog_NoUpdate BEFORE UPDATE ON AuditLog
BEGIN SELECT RAISE(ABORT, 'Audit log entries cannot be changed.'); END;

CREATE TRIGGER TR_AuditLog_NoDelete BEFORE DELETE ON AuditLog
BEGIN SELECT RAISE(ABORT, 'Audit log entries cannot be deleted.'); END;

CREATE TABLE BackupHistory (
    Id         INTEGER PRIMARY KEY AUTOINCREMENT,
    OccurredAt TEXT    NOT NULL DEFAULT (datetime('now', 'localtime')),
    Operation  TEXT    NOT NULL CHECK (Operation IN ('Backup', 'Restore')),
    FilePath   TEXT    NOT NULL,
    Succeeded  INTEGER NOT NULL CHECK (Succeeded IN (0, 1)),
    Verified   INTEGER NOT NULL CHECK (Verified IN (0, 1)),
    Message    TEXT
);

-- ---------------------------------------------------------------- settings and version

INSERT INTO AppSettings (Key, Value) VALUES ('StitchRateMatchMethod', 'Range (inclusive lower and upper stitch count)');
INSERT INTO AppSettings (Key, Value) VALUES ('StitchRateLookupBasis', 'LT stitches per piece');
INSERT INTO AppSettings (Key, Value) VALUES ('BonusSlabMethod', 'Single matching slab; lower inclusive, upper exclusive');
INSERT INTO AppSettings (Key, Value) VALUES ('FormulaVersion', 'PPP-RANGE-PUFFY-v1');
INSERT INTO AppSettings (Key, Value) VALUES ('RowFormula', 'Final rate = stitch rate + Puffy points (if Puffy Used); row points = final rate x pieces');
INSERT INTO AppSettings (Key, Value) VALUES ('Currency', 'PKR');
-- Identifies a file as an Embroidery Bonus database (checked before any restore).
INSERT INTO AppSettings (Key, Value) VALUES ('DatabaseKind', 'EmbroideryBonus');
