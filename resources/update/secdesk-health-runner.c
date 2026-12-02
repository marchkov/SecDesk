/*
 * Minimal setuid-root helper: run privileged tools/health-check.php as runtime_user.
 *
 * Build/install (once, as root, outside the app tree):
 *   gcc -O2 -Wall -o /usr/local/libexec/secdesk-health-runner secdesk-health-runner.c
 *   chown root:secdesk-deploy /usr/local/libexec/secdesk-health-runner
 *   chmod 4750 /usr/local/libexec/secdesk-health-runner
 *
 * Config:
 *   update.health_check_runner = '/usr/local/libexec/secdesk-health-runner'
 *
 * Args: <php> <script> <root> <version> <schema> <runtimeUser>
 */
#define _GNU_SOURCE
#include <errno.h>
#include <grp.h>
#include <pwd.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/types.h>
#include <unistd.h>

static int ends_with(const char *s, const char *suffix)
{
    size_t ls = strlen(s);
    size_t lt = strlen(suffix);
    if (ls < lt) {
        return 0;
    }
    return strcmp(s + (ls - lt), suffix) == 0;
}

int main(int argc, char **argv)
{
    struct passwd *pw;
    const char *script;
    const char *runtime;
    uid_t ruid;
    gid_t rgid;

    if (argc != 7) {
        fprintf(stderr, "usage: secdesk-health-runner <php> <script> <root> <version> <schema> <runtimeUser>\n");
        return 1;
    }

    script = argv[2];
    runtime = argv[6];

    if (strstr(script, "/storage/") != NULL) {
        fprintf(stderr, "refusing storage-hosted script\n");
        return 1;
    }
    if (!ends_with(script, "/tools/health-check.php")) {
        fprintf(stderr, "refusing unexpected script path\n");
        return 1;
    }

    pw = getpwnam(runtime);
    if (pw == NULL) {
        fprintf(stderr, "unknown runtime user\n");
        return 1;
    }
    ruid = pw->pw_uid;
    rgid = pw->pw_gid;

    if (setgid(rgid) != 0) {
        perror("setgid");
        return 1;
    }
    if (initgroups(runtime, rgid) != 0) {
        perror("initgroups");
        return 1;
    }
    if (setuid(ruid) != 0) {
        perror("setuid");
        return 1;
    }

    execv(argv[1], &argv[1]);
    perror("execv");
    return 1;
}
