# Build from the exported phpBB and Gallery trees and the integration tests.
FROM ubuntu:24.04@sha256:541f4bc68ba6724c7bbf055e3f8e9fd1be134f690a5521a22e7904249ed82f09
RUN apt-get -o Acquire::Retries=3 update && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends \
    ca-certificates unzip php8.3-cli php8.3-curl php8.3-gd php8.3-intl php8.3-mbstring \
    php8.3-sqlite3 php8.3-xml php8.3-zip python3-lxml python3-pil python3-urllib3 \
    && rm -rf /var/lib/apt/lists/*
# Composer dependencies are installed during preparation, before image creation.
COPY --chown=10001:10001 phpbb /opt/phpbb
ENV HOME=/tmp LANG=C.UTF-8 TZ=UTC PYTHONDONTWRITEBYTECODE=1
USER 10001:10001
WORKDIR /opt/suite
COPY --chown=10001:10001 gallery /opt/gallery
COPY --chown=10001:10001 suite /opt/suite
CMD ["python3", "-m", "unittest", "discover", "-v"]
