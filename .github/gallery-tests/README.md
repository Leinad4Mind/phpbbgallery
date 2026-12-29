# Gallery regression tests

The integration suite installs phpBB 3.3.19 and the four Gallery extensions on
disposable SQLite boards. It submits forms through the built-in PHP HTTP server,
checks the database and photo files, and runs the unit and functional groups
from `tests/` with the phpBB bootstrap. Some cases change permissions, inject
database errors or stop a request during a commit. These changes apply only to
temporary copies of the board.

## Run locally

From the Gallery repository root, use Bash, Git, PHP CLI with Composer's
prerequisites, and Docker. The build downloads phpBB and its dependencies.
It uses the files in the Git index, so stage any changes you want to test.

```bash
set -e
work=$(mktemp -d)
git clone --quiet --depth 1 --branch release-3.3.19 https://github.com/phpbb/phpbb.git "$work/source"
test "$(git -C "$work/source" rev-parse HEAD)" = 10356c2c3be3804402c7616e18bb53d54c02f143
mkdir -p "$work/board/phpbb" "$work/board/gallery"
git -C "$work/source" checkout-index --all --prefix="$work/board/phpbb/"
git checkout-index --all --prefix="$work/board/gallery/"
cp -R "$work/board/gallery/.github/gallery-tests/"{Dockerfile,suite} "$work/board/"
(cd "$work/board/phpbb" && bash ../gallery/.github/gallery-tests/dependencies.sh)
docker build -t gallery-regression "$work/board"
docker run --rm --network none --read-only --cap-drop ALL \
    -e GALLERY_REQUIRE_PERMISSIONS=1 --security-opt=no-new-privileges \
    --pids-limit 96 --memory=3g --tmpfs /tmp:rw,size=1800m,mode=1777 gallery-regression
```

To run a single module, append `python3 -m unittest -v test_import` to the
Docker run command. The container runs as an unprivileged user. The tests use
only loopback connections. Delete the temporary build directory after use.

## Other checks

The [Tests workflow](../workflows/tests.yml) also runs the upload widget in
Chromium, exercises file locking and permissions on Windows, checks the
distribution archive, and validates all four extensions with EPV. The other
database jobs use the phpBB unit test configuration for each database engine.
