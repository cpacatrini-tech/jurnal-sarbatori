-- Codurile participanților, păstrate criptate (le vede doar administratorul) și marcate „dat” când le-ai trimis.
ALTER TABLE `{P}users` ADD COLUMN code_enc VARCHAR(255) NULL, ADD COLUMN given_at DATETIME NULL;
