<?php

declare(strict_types=1);

// "Was this helpful?" on the questions and answers page: one row per vote, with the question's id, yes or no and the
// time. No address, name or cookie is stored; a vote needs no account.
return [
    <<<'SQL'
CREATE TABLE qa_feedback (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    question VARCHAR(80) NOT NULL,
    helpful TINYINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    KEY qa_feedback_question (question, helpful),
    KEY qa_feedback_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL,
];
