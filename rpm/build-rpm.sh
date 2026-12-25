#!/bin/bash
#
#    KloxoNext - build the RPM:  bash rpm/build-rpm.sh [--release=N] [--srpm]
#
#    The sources are the git tree (committed files plus uncommitted changes of tracked
#    files); the version comes from kloxo/bin/kloxoversion ("9.0.0-1").
#    rpmbuild runs here when installed, otherwise in an almalinux:9 container (docker).
#    Result: rpm/RPMS/kloxonext-<version>-<release>.el9.noarch.rpm
#    --srpm: the source package instead, for COPR: rpm/SRPMS/kloxonext-<version>-<release>.src.rpm
#

set -e -o pipefail

top="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "${top}"

ver="$(cut -d- -f1 kloxo/bin/kloxoversion | tr -d '[:space:]')"
rel="$(cut -s -d- -f2 kloxo/bin/kloxoversion | tr -d '[:space:]')"
rel="${rel:-1}"

mode=-bb
kind=RPMS

for a in "$@" ; do
	case "${a}" in
		--srpm) mode=-bs ; kind=SRPMS ;;
		--release=*) rel="${a#*=}" ;;
	esac
done

out="${top}/rpm"
mkdir -p "${out}/SOURCES" "${out}/${kind}"

# tracked files as they are now (git stash create: the working tree, without touching it)
tree="$(git stash create 2>/dev/null || true)"
tree="${tree:-HEAD}"
git archive --format=tar.gz --prefix="kloxonext-${ver}/" -o "${out}/SOURCES/kloxonext-${ver}.tar.gz" "${tree}"

echo "- sources: rpm/SOURCES/kloxonext-${ver}.tar.gz (${tree})"

# the version goes into the spec: COPR rebuilds the source package without our defines
spec="${out}/SOURCES/kloxonext.spec"
{ printf '%%global kn_version %s\n%%global kn_release %s\n' "${ver}" "${rel}" ; cat "${out}/kloxonext.spec" ; } > "${spec}"

dist=''
found='/tmp/knrpm/RPMS/noarch/*.rpm'

if [[ "${kind}" == "SRPMS" ]] ; then
	# one source package for all versions of the distribution
	dist='--define "dist %{nil}"'
	found='/tmp/knrpm/SRPMS/*.src.rpm'
fi

build='rpmbuild '"${mode}"' --define "_topdir /tmp/knrpm" '"${dist}"' /tmp/knrpm/SPECS/kloxonext.spec'
prep='mkdir -p /tmp/knrpm/SOURCES /tmp/knrpm/SPECS && cp SRC/rpm/SOURCES/kloxonext-'"${ver}"'.tar.gz /tmp/knrpm/SOURCES/ && cp SRC/rpm/SOURCES/kloxonext.spec /tmp/knrpm/SPECS/'
copy='cp '"${found}"' SRC/rpm/'"${kind}"'/'

if command -v rpmbuild >/dev/null 2>&1 ; then
	bash -c "${prep//SRC/${top}} && ${build} && ${copy//SRC/${top}}"
else
	MSYS_NO_PATHCONV=1 docker run --rm -v "${top}:/src" almalinux:9 bash -c \
		"dnf -y -q install rpm-build >/dev/null && ${prep//SRC//src} && ${build} && ${copy//SRC//src}"
fi

ls -l "${out}/${kind}/"kloxonext-"${ver}"-"${rel}".*rpm
