-- NimVor website: upgrade the database to migration 0009 ("Was this helpful?" on the questions and answers page).
--
-- For a site that was set up before this version and has no terminal access.
-- Run it ONCE, on the site's own database, with phpMyAdmin (Import, or the SQL tab) or your host's database tool.
-- It creates the `qa_feedback` table and records the migration so `bin/site migrate` skips it. The table keeps only
-- the id of the question, yes or no, and the time of each vote. Without it the buttons still show, but a vote is not saved.
-- A new site needs none of this: the setup page creates everything. Running it twice stops with an error
-- ("table already exists"); that is harmless, nothing is changed by the second attempt.

CREATE TABLE qa_feedback (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    question VARCHAR(80) NOT NULL,
    helpful TINYINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    KEY qa_feedback_question (question, helpful),
    KEY qa_feedback_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO migrations (name, applied_at) VALUES ('0009_qa_feedback', UTC_TIMESTAMP());
