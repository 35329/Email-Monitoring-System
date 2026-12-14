#!/usr/bin/env python3
"""CGI fallback, for when cPanel has no "Setup Python App".

Upload to a folder under public_html (e.g. public_html/ehm-probe/), chmod 755, keep Unix
line endings, and add the .htaccess from this folder. If the first line's interpreter is
wrong, change it to the path preflight.py listed (e.g. /usr/bin/python3.9).
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from wsgiref.handlers import CGIHandler  # noqa: E402

from probe_app import application  # noqa: E402

CGIHandler().run(application)
