-- Migration 031: Add effective_question_count to lernito_shelf_content
-- Stores the effective (sub-parts expanded, descriptive removed) question count
-- as computed by the Node shelf service. PHP never computes this value.
-- NULL = unknown / not yet computed / hash mismatch.

ALTER TABLE `lernito_shelf_content`
ADD COLUMN `effective_question_count` INT UNSIGNED DEFAULT NULL
AFTER `question_count`;