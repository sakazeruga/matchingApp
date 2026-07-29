-- category_code カラムを VARCHAR(4) → VARCHAR(8) に拡張
-- （'I_cute' → 'IC' にリネームしたため不要だが、念のため実行推奨）
ALTER TABLE assessment_scores
    MODIFY COLUMN category_code VARCHAR(8) NOT NULL;
