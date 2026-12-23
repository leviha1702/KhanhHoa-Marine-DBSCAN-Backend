"""A1 · Tầng 1 (unit Python) · F2.2: phân loại lỗi của python/download_copernicus.py (credentials, network, request, unknown).

Chạy: python3 -m unittest discover -s tests/a1/python -v   (trong container app, thư mục /var/www/html)
"""
import os
import sys
import unittest

sys.path.insert(0, os.path.join(os.path.dirname(__file__), "..", "..", "..", "python"))
import download_copernicus as dc  # noqa: E402


class CredentialsError(Exception):
    pass


class ClassifyTest(unittest.TestCase):
    def test_classify_unauthorized_isCredentials(self):
        self.assertEqual("credentials", dc.classify(CredentialsError("HTTP 401 Unauthorized"))[0])

    def test_classify_connectionError_isNetwork(self):
        self.assertEqual("network", dc.classify(ConnectionError("Max retries exceeded with url"))[0])

    def test_classify_timeout_isNetwork(self):
        self.assertEqual("network", dc.classify(TimeoutError("read timed out"))[0])

    def test_classify_outOfBounds_isRequest(self):
        code, message = dc.classify(ValueError("Some of your subset selection are outside of the dataset bounds"))
        self.assertEqual("request", code)
        self.assertIn("outside of the dataset bounds", message)

    def test_classify_other_isUnknownWithTypeName(self):
        code, message = dc.classify(ZeroDivisionError("a1 boom"))
        self.assertEqual("unknown", code)
        self.assertIn("ZeroDivisionError: a1 boom", message)

    def test_classify_requestMessageLongerThan300_isTruncated(self):
        code, message = dc.classify(ValueError("variable not available " + "x" * 1000))
        self.assertEqual("request", code)
        self.assertLessEqual(len(message), len("Copernicus Marine từ chối yêu cầu: ") + 300)

    def test_classify_boundsErrorWhoseCoordinateContains401_isStillRequest(self):
        # Vùng có kinh độ 109.401: lỗi "ngoài khung" không được nhầm thành lỗi tài khoản vì chuỗi "401".
        exc = ValueError("Some of your subset selection [109.401, 111.5] for the longitude dimension exceed the dataset coordinates bounds")
        self.assertEqual("request", dc.classify(exc)[0])


if __name__ == "__main__":
    unittest.main()
