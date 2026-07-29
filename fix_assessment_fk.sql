-- assessment_responses の外部キー制約を削除
-- （設問はPHPで管理するため、DBのassessment_questionsテーブルとの紐付け不要）
ALTER TABLE assessment_responses DROP FOREIGN KEY fk_aresp_question;
