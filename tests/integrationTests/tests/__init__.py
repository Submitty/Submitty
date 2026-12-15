import importlib.util
import pkgutil
import sys

__all__ = []
for finder, module_name, is_pkg in pkgutil.iter_modules(__path__):
    __all__.append(module_name)
    spec = finder.find_spec(module_name)
    module = importlib.util.module_from_spec(spec)
    sys.modules[module_name] = module
    spec.loader.exec_module(module)
    exec("%s = module" % module_name)
