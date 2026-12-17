import importlib.util
import json
from pathlib import Path
import tempfile
import unittest

spec = importlib.util.spec_from_file_location("workspace", Path(__file__).with_name("with-workspace.py"))
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)


class WorkspaceTests(unittest.TestCase):
    def test_selection_isolates_data_without_changing_subscription_auth(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            manifest = root / "workspace.json"
            manifest.write_text(json.dumps({"version": 1, "id": "clean_test", "database": "orbit_clean_test", "redis_db": 8}))
            original = {"ORBIT_EXECUTION_MODE": "subscription_only", "ORBIT_NATIVE_SUBSCRIPTIONS_ENABLED": "true", "REDIS_URL": "redis://fixture:unused@localhost:6379/0?db=0"}
            env = module.workspace_environment(root, manifest, original)
            self.assertEqual(env["DB_DATABASE"], "orbit_clean_test")
            self.assertEqual(env["REDIS_URL"], "redis://fixture:unused@localhost:6379/8")
            self.assertEqual(env["ORBIT_EXECUTION_MODE"], "subscription_only")
            self.assertEqual(env["ORBIT_NATIVE_SUBSCRIPTIONS_ENABLED"], "true")
            self.assertEqual(env["ORBIT_TESTING_ENDPOINTS"], "false")
            self.assertEqual(env["ORBIT_PROOF_SCHEDULE"], "false")
            self.assertEqual(env["ORBIT_NATIVE_CLAUDE_CONFIG_DIR"], str(root / "services/agent/var/subscription/claude"))
            self.assertNotEqual(env["ORBIT_AGENT_STATE_DIR"], env["ORBIT_NATIVE_CLAUDE_CONFIG_DIR"])
            self.assertEqual(original["REDIS_URL"], "redis://fixture:unused@localhost:6379/0?db=0")

    def test_missing_selection_runs_against_the_configured_database(self):
        original = {"DB_DATABASE": "orbit", "REDIS_DB": "0"}
        env = module.workspace_environment(Path("/unused"), Path("/missing-orbit-workspace.json"), original)
        self.assertEqual(env, original)
        self.assertIsNot(env, original)

    def test_invalid_database_and_redis_selection_refused(self):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / "workspace.json"
            for data in [{"version": 1, "id": "clean_test", "database": "orbit", "redis_db": 8}, {"version": 1, "id": "clean_test", "database": "orbit_clean_test", "redis_db": 0}, []]:
                path.write_text(json.dumps(data))
                with self.assertRaises(ValueError):
                    module.workspace_environment(Path(directory), path, {})


if __name__ == "__main__":
    unittest.main()
