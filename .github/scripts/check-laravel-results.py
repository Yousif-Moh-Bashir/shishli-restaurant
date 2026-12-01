"""Reject incomplete, skipped or failing mandatory Laravel CI coverage."""
import sys
import xml.etree.ElementTree as ET
from collections import Counter
from pathlib import Path


REQUIRED = {
    'Tests\\Unit\\OrderStateMachineTest': 1,
    'Tests\\Unit\\PaymentStateMachineTest': 1,
    'Tests\\Feature\\CashPaymentTest': 1,
    'Tests\\Feature\\InternalDeliveryTest': 1,
    'Tests\\Feature\\OrderLifecycleTest': 1,
    'Tests\\Feature\\OrderAccessTest': 1,
    'Tests\\Feature\\PaymentPolicyTest': 1,
    'Tests\\Feature\\PaymentWebhookTest': 1,
    'Tests\\Feature\\OrderCancellationTest': 1,
    'Tests\\Feature\\RolesAndPermissionsTest': 1,
    'Tests\\Feature\\AdminIntegrationSecurityTest': 1,
    'Tests\\Feature\\AuditAccessBoundaryTest': 1,
    'Tests\\Feature\\ProductionConfigurationTest': 1,
    'Tests\\Feature\\InventoryConcurrencyTest': 1,
    'Tests\\Feature\\DriverAcceptanceConcurrencyTest': 2,
    'Tests\\Feature\\CouponCheckoutConcurrencyTest': 2,
    'Tests\\Feature\\AdminStaffConcurrencyTest': 1,
    'Tests\\Feature\\AdminRoleMysqlValidationTest': 1,
    'Tests\\Feature\\OrderPlacementMysqlTest': 1,
    'Tests\\Feature\\CiServicesIntegrationTest': 5,
}

REPORTS = {
    'laravel-junit.xml': {
        'Tests\\Feature\\CashPaymentTest': 1,
        'Tests\\Feature\\PaymentWebhookTest': 1,
        'Tests\\Feature\\OrderCancellationTest': 1,
    },
    'services-junit.xml': {'Tests\\Feature\\CiServicesIntegrationTest': 5},
    'finance-junit.xml': {
        'Tests\\Feature\\FinanceApiTest': 1,
        'Tests\\Feature\\FinanceHardeningTest': 1,
        'Tests\\Feature\\FinanceOperationalReviewTest': 1,
        'Tests\\Feature\\FinanceSettingsMigrationTest': 1,
        'Tests\\Feature\\FinanceMysqlConcurrencyTest': 1,
    },
    'printing-junit.xml': {'Tests\\Feature\\OrderPrintingTest': 1},
    'delivery-races-junit.xml': {
        'Tests\\Feature\\DeliveryExceptionsMysqlConcurrencyTest': 10,
        'Tests\\Feature\\DriverAcceptanceConcurrencyTest': 2,
    },
    'delivery-workflow-junit.xml': {
        'Tests\\Feature\\DeliveryExceptionsTest': 1,
        'Tests\\Feature\\InternalDeliveryTest': 1,
    },
    'delivery-sqlite-junit.xml': {'Tests\\Feature\\DeliveryExceptionsTest': 4},
}


def check(directory):
    counts = Counter()
    executed = set()
    for filename, minimums in REPORTS.items():
        path = Path(directory) / filename
        report_counts = Counter()
        root = ET.parse(path).getroot()
        cases = list(root.iter('testcase'))
        if not cases:
            raise ValueError(f'Empty JUnit report: {path}')
        for suite in root.iter('testsuite'):
            if any(int(suite.get(key, '0')) for key in ('errors', 'failures', 'skipped')):
                raise ValueError(f'Unsuccessful or skipped tests in {path}')
        for case in cases:
            if any(case.find(tag) is not None for tag in ('failure', 'error', 'skipped')):
                raise ValueError(f'Unsuccessful test: {case.get("name")}')
            classname = case.get('class') or case.get('classname', '').replace('.', '\\')
            name = case.get('name')
            if not classname or not name:
                raise ValueError(f'Missing test identity in {path}')
            identity = (classname, name)
            if identity in executed:
                raise ValueError(f'Test executed more than once: {classname}::{name}')
            executed.add(identity)
            report_counts[classname] += 1
        for classname, minimum in minimums.items():
            if report_counts[classname] < minimum:
                raise ValueError(f'Missing coverage in {path}: {classname} ({report_counts[classname]}/{minimum})')
        counts.update(report_counts)
    for classname, minimum in REQUIRED.items():
        if counts[classname] < minimum:
            raise ValueError(f'Missing mandatory coverage: {classname} ({counts[classname]}/{minimum})')
    return counts


if __name__ == '__main__':
    result = check(sys.argv[1])
    print(f'Validated {sum(result.values())} unique tests across {len(REPORTS)} mandatory reports; no skips/errors/failures')
