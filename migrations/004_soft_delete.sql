ALTER TABLE folders
  ADD COLUMN deleted_at DATETIME(6) NULL,
  ADD KEY folders_owner_deleted (owner_id, deleted_at);

ALTER TABLE notes
  ADD COLUMN deleted_at DATETIME(6) NULL,
  ADD KEY notes_owner_deleted (owner_id, deleted_at);
