"""A1 · vòng 2 · Tầng 1 (unit Python) · BUG-R1-21: mã HTTP 401/403 đứng riêng mới là lỗi tài khoản, số trong tọa độ thì không.

Chạy: python3 -m unittest discover -s tests/a1/python -v   (trong container app, thư mục /var/www/html)
"""
import os
import sys
import unittest

sys.path.insert(0, os.path.join(os.path.dirname(__file__), "..", "..", "..", "python"))
import download_copernicus as dc  # noqa: E402


class HTTPError(Exception):
    pass


class ClassifyHttpCodeTest(unittest.TestCase):
    def assertCode(self, expected, exc):
        self.assertEqual(expected, dc.classify(exc)[0], str(exc))

    def test_urllibStyle403_isCredentials(self):
        self.assertCode("credentials", HTTPError("HTTP Error 403: Forbidden"))

    def test_requestsStyle401_isCredentials(self):
        self.assertCode("credentials", HTTPError("401 Client Error: for url: https://auth.marine.copernicus.eu/token"))

    def test_statusEquals403_isCredentials(self):
        self.assertCode("credentials", HTTPError("status=403 body=..."))

    def test_codeInParentheses_isCredentials(self):
        self.assertCode("credentials", HTTPError("server answered (401)"))

    def test_coordinateWith401AfterDot_isNotCredentials(self):
        self.assertCode("request", ValueError("Coordinate 109.401 is outside of the dataset bounds"))

    def test_coordinateWith403AfterDot_isNotCredentials(self):
        self.assertCode("request", ValueError("latitude 12.403 outside of the dataset bounds"))

    def test_longerNumbers_areNotCredentials(self):
        self.assertCode("unknown", RuntimeError("read 4013 bytes then 1401 rows"))
        self.assertCode("unknown", RuntimeError("id 40130"))

    def test_403BeforeDecimalPart_isNotCredentials(self):
        self.assertCode("unknown", RuntimeError("value 403.5 kg"))


if __name__ == "__main__":
    unittest.main()
