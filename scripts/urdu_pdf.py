"""Convert server-generated ALMS print HTML to an A4 Unicode PDF.
No external URLs, scripts, local file reads via HTML, or uploaded HTML are allowed.
"""
import base64
import re
import resource
import sys

# Fail closed on runaway rendering, including unexpectedly large inline assets.
resource.setrlimit(resource.RLIMIT_AS, (768 * 1024 * 1024, 768 * 1024 * 1024))
resource.setrlimit(resource.RLIMIT_CPU, (25, 25))

from weasyprint import HTML, URLFetcher


class EmbeddedAssetsOnly(URLFetcher):
    def fetch(self, url, headers=None):
        if len(url) > 3 * 1024 * 1024 or not re.fullmatch(
            r"data:(?:image/(?:png|jpeg|webp)|font/woff2);base64,[A-Za-z0-9+/=]+", url
        ):
            raise ValueError("Only embedded raster images and bundled fonts are allowed")
        media, encoded = url.split(";base64,", 1)
        payload = base64.b64decode(encoded, validate=True)
        signatures = {
            "data:image/png": payload.startswith(b"\x89PNG\r\n\x1a\n"),
            "data:image/jpeg": payload.startswith(b"\xff\xd8\xff"),
            "data:image/webp": payload[:4] == b"RIFF" and payload[8:12] == b"WEBP",
            "data:font/woff2": payload.startswith(b"wOF2"),
        }
        if not signatures.get(media, False):
            raise ValueError("Embedded asset does not match its declared format")
        return super().fetch(url, headers=headers)


def main():
    raw = sys.stdin.buffer.read(8 * 1024 * 1024 + 1)
    if len(raw) > 8 * 1024 * 1024:
        raise ValueError("Document input exceeds limit")
    document = HTML(string=raw.decode("utf-8"), url_fetcher=EmbeddedAssetsOnly(
        allowed_protocols=["data"], allow_redirects=False, fail_on_errors=True
    ))
    result = document.write_pdf()
    if len(result) > 20 * 1024 * 1024 or not result.startswith(b"%PDF-"):
        raise ValueError("Invalid PDF result")
    sys.stdout.buffer.write(result)


if __name__ == "__main__":
    main()
