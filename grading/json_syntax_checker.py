#!/usr/bin/env python3
"""JSON syntax checker for Submitty configuration files."""

import argparse
import os
import json
import re
import traceback
import sys
import collections

duplicate_keys = []


def detect_duplicate_keys(list_of_pairs):
    """https://gist.github.com/htv2012/ad8c19ac43e128aa7ee1"""
    key_count = collections.Counter(k for k, _ in list_of_pairs)
    duplicates = ", ".join(f"'{k}'" for k, v in key_count.items() if v > 1)

    if len(duplicates) != 0:
        duplicate_keys.append(duplicates)

    return dict(list_of_pairs)


def ascii_safe(text):
    """Escape anything the build log cannot carry.

    The daemon decodes the build output as ASCII, so a single non-ASCII byte
    echoed from the config would leave the instructor an empty log.
    """
    return text.encode("ascii", "backslashreplace").decode("ascii")


def print_error_context(contents, line_number, column_number, radius=2):
    """Print context around the line where syntax error occurred."""
    # Not splitlines(): it drops the empty final line, which is exactly where
    # a config that ends mid-value reports its error.
    lines = contents.split("\n")
    start = max(line_number - radius, 1)
    end = min(line_number + radius, len(lines))
    line_number_width = len(str(end))

    print("ERROR: Context from the generated config used during this build:")
    for current_line in range(start, end + 1):
        marker = ">" if current_line == line_number else " "
        line_content = lines[current_line - 1]
        print(f"{marker} {current_line:>{line_number_width}} | {ascii_safe(line_content)}")
        if current_line == line_number:
            # Escaping widens non-ASCII characters, so measure the escaped
            # prefix instead of trusting the reported column.
            prefix = line_content[: max(column_number - 1, 0)]
            caret_padding = len(ascii_safe(prefix))
            print(f"  {' ' * line_number_width} | {' ' * caret_padding}^")


def main():
    """Load JSON file and validate syntax."""
    parser = argparse.ArgumentParser(
        description=("Preprocess a instructor config json to prepare it for main_configure.cpp")
    )
    parser.add_argument(
        "file",
        metavar="file_name",
        type=str,
        help="File name of JSON file to validate",
    )
    args = parser.parse_args()
    if not os.path.isfile(args.file):
        raise SystemExit(f"Cannot find JSON file '{args.file}' to validate")

    with open(args.file, "r", encoding="utf-8") as input_file:
        j_string = input_file.read()

    # Remove cpp # markers
    # Keep the leading newline: dropping it shifts every later line number,
    # and the retained complete_config.json still has the markers in it.
    j_string = re.sub("(^|\n)#[^\n]*(?=\n)", lambda match: match.group(1), j_string)

    # Attempt to load the instructor json.
    try:
        output = json.loads(j_string, object_pairs_hook=detect_duplicate_keys)

        if duplicate_keys:
            # Print each level of duplicate keys in reverse order
            # (outer most to inner most)
            keys_str = ", ".join(f"{{ {keys} }}" for keys in reversed(duplicate_keys))
            print(f"WARNING: Duplicate JSON key(s) found - {ascii_safe(keys_str)}")
    except json.JSONDecodeError as error:
        print(f"ERROR: Could not load {args.file}")
        print(
            "ERROR: "
            f"{error.msg} at line {error.lineno}, column {error.colno} "
            f"(character {error.pos})"
        )
        print(
            "ERROR: These line and column numbers refer to the preprocessed "
            "config file used during the build."
        )
        print_error_context(j_string, error.lineno, error.colno)
        sys.exit(1)
    except Exception:  # pylint: disable=broad-exception-caught
        print(f"ERROR: Could not load {args.file}")
        traceback.print_exc()
        sys.exit(1)

    with open(args.file, "w", encoding="utf-8") as out_file:
        json.dump(output, out_file, indent=4, sort_keys=True)


if __name__ == "__main__":
    main()
