import importlib.util
import sys
import tempfile
import unittest
import xml.etree.ElementTree as ET
from pathlib import Path

sys.dont_write_bytecode = True
spec = importlib.util.spec_from_file_location('coverage_gate', Path(__file__).with_name('check-laravel-results.py'))
gate = importlib.util.module_from_spec(spec)
spec.loader.exec_module(gate)


class CoverageGateTest(unittest.TestCase):
    def write_reports(self, directory, omit=None, outcome=None, too_few=None):
        anchored = {classname for minimums in gate.REPORTS.values() for classname in minimums}
        for filename, minimums in gate.REPORTS.items():
            suite = ET.Element('testsuite', errors='0', failures='0', skipped='0')
            cases = dict(minimums)
            if filename == 'laravel-junit.xml':
                cases.update({name: minimum for name, minimum in gate.REQUIRED.items() if name not in anchored})
            for classname, minimum in cases.items():
                if classname == omit:
                    continue
                for number in range(1 if classname == too_few else minimum):
                    case = ET.SubElement(suite, 'testcase', {'class': classname, 'name': f'{filename}_{number}'})
                    if outcome and classname.endswith('DriverAcceptanceConcurrencyTest'):
                        ET.SubElement(case, outcome)
            path = Path(directory) / filename
            ET.ElementTree(suite).write(path)
        return Path(directory)

    def test_complete_executed_coverage_is_accepted(self):
        with tempfile.TemporaryDirectory() as directory:
            self.assertGreaterEqual(len(gate.check(self.write_reports(directory))), len(gate.REQUIRED))

    def test_missing_service_coverage_is_rejected(self):
        with tempfile.TemporaryDirectory() as directory:
            with self.assertRaises(ValueError):
                gate.check(self.write_reports(directory, omit='Tests\\Feature\\CiServicesIntegrationTest'))

    def test_skipped_failed_or_errored_tests_are_rejected_even_if_suite_counters_say_zero(self):
        for outcome in ('skipped', 'failure', 'error'):
            with self.subTest(outcome=outcome), tempfile.TemporaryDirectory() as directory:
                with self.assertRaises(ValueError):
                    gate.check(self.write_reports(directory, outcome=outcome))

    def test_missing_concurrency_provider_case_is_rejected(self):
        with tempfile.TemporaryDirectory() as directory:
            with self.assertRaises(ValueError):
                gate.check(self.write_reports(directory, too_few='Tests\\Feature\\DriverAcceptanceConcurrencyTest'))

    def test_missing_report_is_rejected(self):
        with tempfile.TemporaryDirectory() as directory:
            with self.assertRaises(FileNotFoundError):
                gate.check(directory)

    def test_malformed_report_is_rejected(self):
        with tempfile.TemporaryDirectory() as directory:
            path = self.write_reports(directory) / 'laravel-junit.xml'
            path.write_text('<testsuite>')
            with self.assertRaises(ET.ParseError):
                gate.check(directory)

    def test_suite_error_counters_are_rejected_even_without_case_error_nodes(self):
        with tempfile.TemporaryDirectory() as directory:
            path = self.write_reports(directory) / 'laravel-junit.xml'
            document = ET.parse(path)
            document.getroot().set('errors', '1')
            document.write(path)
            with self.assertRaises(ValueError):
                gate.check(directory)

    def test_duplicate_test_across_jobs_is_rejected(self):
        with tempfile.TemporaryDirectory() as directory:
            reports = self.write_reports(directory)
            main = reports / 'laravel-junit.xml'
            document = ET.parse(main)
            delivery_case = ET.parse(reports / 'delivery-workflow-junit.xml').find('testcase')
            document.getroot().append(delivery_case)
            document.write(main)
            with self.assertRaises(ValueError):
                gate.check(directory)


if __name__ == '__main__':
    unittest.main()
