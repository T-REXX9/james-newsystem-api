-- Daily Call Q&A: pictures, videos and PDFs attached to an answer.
-- JSON list of {filename, name, mime, bytes}; files live in
-- storage/daily-call-qa-attachments. Changing the list bumps the subject's
-- version so staff read it again.
ALTER TABLE daily_call_qa_subjects ADD COLUMN attachments TEXT NULL AFTER answer;
