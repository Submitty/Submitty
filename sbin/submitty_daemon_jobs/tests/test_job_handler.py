import unittest
from pathlib import Path
from queue import Empty, Queue
from tempfile import TemporaryDirectory
from unittest.mock import Mock, patch

from submitty_jobs.handler import watch_queue
from watchdog.events import FileCreatedEvent, FileDeletedEvent


class TestJobWatcher(unittest.TestCase):
    def test_startup_scan_recovers_jobs_without_queuing_watcher_events_twice(self):
        with TemporaryDirectory() as directory:
            queue_dir = Path(directory)
            pending = queue_dir / "existing.json"
            during_startup = queue_dir / "pdf_annotation_startup.json"
            noticed_by_watcher = queue_dir / "pdf_annotation_noticed.json"
            pending.touch()
            (queue_dir / "PROCESSING_existing.json").touch()
            queue = Queue()
            observer = Mock()

            def publish_during_startup():
                during_startup.touch()
                noticed_by_watcher.touch()
                handler = observer.schedule.call_args.args[0]
                handler.on_created(FileCreatedEvent(str(noticed_by_watcher)))

            observer.start.side_effect = publish_during_startup
            with (
                patch("submitty_jobs.handler.Observer", return_value=observer),
                patch("submitty_jobs.handler.logMessage"),
            ):
                self.assertIs(watch_queue(queue, queue_dir), observer)
                handler = observer.schedule.call_args.args[0]
                handler.on_created(FileCreatedEvent(str(during_startup)))

                dispatched = [queue.get_nowait() for _ in range(3)]
                self.assertCountEqual(
                    dispatched, [pending.name, during_startup.name, noticed_by_watcher.name]
                )
                with self.assertRaises(Empty):
                    queue.get_nowait()

                # After a worker removes a job, a later request can reuse the same name.
                during_startup.unlink()
                handler.on_deleted(FileDeletedEvent(str(during_startup)))
                during_startup.touch()
                handler.on_created(FileCreatedEvent(str(during_startup)))
                self.assertEqual(queue.get_nowait(), during_startup.name)
