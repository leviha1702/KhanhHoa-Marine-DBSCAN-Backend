"""A1 · vòng 2 · Tái hiện lỗi (ĐỎ cho tới khi sửa).

BUG-R2-A1-4: regex BUG-R1-21 `(?<![\\d.])40[13](?![\\d.])` loại cả mã đứng cuối câu có dấu chấm ("... 403."),
vì lookahead cấm mọi dấu "." chứ không chỉ "." theo sau là chữ số. Lỗi tài khoản bị xếp sai thành "unknown".
"""
import os
import sys
import unittest

sys.path.insert(0, os.path.join(os.path.dirname(__file__), "..", "..", "..", "python"))
import download_copernicus as dc  # noqa: E402


class BugReproTest(unittest.TestCase):
    def test_codeAtEndOfSentence_isCredentials(self):
        self.assertEqual("credentials", dc.classify(RuntimeError("Request rejected with status 403."))[0])

    def test_codeAtEndOfSentence401_isCredentials(self):
        self.assertEqual("credentials", dc.classify(RuntimeError("Server returned HTTP 401."))[0])


if __name__ == "__main__":
    unittest.main()
