# Necessary imports. Provides library functions to ease writing tests.
from lib import testcase

import json
import os


@testcase
def default_autograding_method(test):
    # The config.json for this test does not specify an autograding_method.
    config_path = os.path.join(test.testcase_path, "assignment_config", "complete_config.json")
    with open(config_path) as infile:
        method = json.load(infile)["autograding_method"]
    if method != "docker":
        raise RuntimeError(f"Expected the default autograding_method to be docker, got {method}")


@testcase
def correct_json_output(test):
    test.run_validator()  # Runs validator.out with default arguments
    # Check differences on output files. Files within the data directory are compared with
    # their counterparts in the validation directory.
    test.json_diff("test02/0_diff.json")
    test.json_diff("results.json")
