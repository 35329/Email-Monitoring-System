"""Entry point for cPanel "Setup Python App" (Passenger). Point the app's startup file here."""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from probe_app import application  # noqa: E402,F401
