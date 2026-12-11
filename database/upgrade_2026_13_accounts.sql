USE bde_app;

ALTER TABLE users
    ADD COLUMN first_name VARCHAR(80) NOT NULL DEFAULT '' AFTER role_id,
    ADD COLUMN last_name VARCHAR(80) NOT NULL DEFAULT '' AFTER first_name;

UPDATE users
SET first_name = 'Nina', last_name = 'Étudiante'
WHERE email = 'etudiant@ipssi.fr' AND full_name = 'Nina Étudiante';

UPDATE users
SET first_name = 'Camille', last_name = 'Modération'
WHERE email = 'moderateur@ipssi.fr' AND full_name = 'Camille Modération';

INSERT INTO roles (code, label) VALUES
    ('eleve_admin', 'Élève administrateur'),
    ('owner', 'Owner principal')
ON DUPLICATE KEY UPDATE label = VALUES(label);