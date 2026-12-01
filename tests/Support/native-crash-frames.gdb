# GDB batch script: allowlisted symbolic frames only. No args/locals/memory.
set pagination off
python
import gdb
import os
import re

def safe_token(value):
    if value is None:
        return "unknown"
    token = str(value)
    if re.fullmatch(r"[A-Za-z0-9_.:@+~-]{1,160}", token):
        return token
    return "unknown"

frame = gdb.newest_frame()
index = 0
while frame is not None and index < 32:
    function = "unknown"
    module = "unknown_or_main"
    source = "unknown"
    line = 0
    try:
        function = safe_token(frame.name())
        library = gdb.solib_name(frame.pc())
        if library:
            module = safe_token(os.path.basename(library))
        sal = frame.find_sal()
        if sal.symtab:
            source = safe_token(os.path.basename(sal.symtab.filename))
        line = max(0, int(sal.line))
    except gdb.error:
        pass
    print("KIDS_NATIVE_FRAME index=%d function=%s module=%s source=%s line=%d" %
          (index, function, module, source, line))
    index += 1
    try:
        frame = frame.older()
    except gdb.error:
        break
end
