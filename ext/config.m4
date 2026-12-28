dnl Build configuration for the ladybug extension.
dnl
dnl   phpize && ./configure --enable-ladybug && make
dnl
dnl liblbug is linked dynamically by default. --enable-ladybug-static links the static
dnl archive instead, which produces a self-contained .so at the cost of ~20 MB and a
dnl dependency on the C++ runtime (liblbug is a C++ library behind a C API).

dnl Default yes, which is the convention for an extension that lives outside php-src: PIE runs
dnl `./configure` with no arguments at all unless the installer passes a declared option, so a
dnl default of `no` would make `pie install` build nothing and exit successfully.
PHP_ARG_ENABLE([ladybug],
  [whether to enable LadybugDB support],
  [AS_HELP_STRING([--enable-ladybug],
    [Enable LadybugDB support (default: yes)])],
  [yes])

PHP_ARG_WITH([liblbug],
  [where to find liblbug],
  [AS_HELP_STRING([--with-liblbug=DIR],
    [Directory holding lbug.h and liblbug (default: search .., ../lib, /usr/local, /usr, /opt/homebrew)])],
  [yes],
  [no])

PHP_ARG_ENABLE([ladybug-static],
  [whether to link liblbug statically],
  [AS_HELP_STRING([--enable-ladybug-static],
    [Link liblbug statically; requires liblbug.a and a C++ runtime])],
  [no],
  [no])

if test "$PHP_LADYBUG" != "no"; then

  dnl -- locate lbug.h -------------------------------------------------------------

  LBUG_SEARCH_DIRS="$srcdir/.. $srcdir/../lib /usr/local /usr /opt/homebrew"
  if test "$PHP_LIBLBUG" != "yes" && test "$PHP_LIBLBUG" != "no"; then
    LBUG_SEARCH_DIRS="$PHP_LIBLBUG $PHP_LIBLBUG/lib $LBUG_SEARCH_DIRS"
  fi

  AC_MSG_CHECKING([for lbug.h])
  LBUG_INCLUDE_DIR=""
  for dir in $LBUG_SEARCH_DIRS; do
    if test -r "$dir/lbug.h"; then
      LBUG_INCLUDE_DIR="$dir"
      break
    fi
    if test -r "$dir/include/lbug.h"; then
      LBUG_INCLUDE_DIR="$dir/include"
      break
    fi
  done

  if test -z "$LBUG_INCLUDE_DIR"; then
    AC_MSG_RESULT([not found])
    AC_MSG_ERROR([lbug.h not found. Download a liblbug release and pass --with-liblbug=DIR.
Searched: $LBUG_SEARCH_DIRS])
  fi
  AC_MSG_RESULT([$LBUG_INCLUDE_DIR])
  PHP_ADD_INCLUDE([$LBUG_INCLUDE_DIR])

  dnl -- locate the library itself -------------------------------------------------

  if test "$PHP_LADYBUG_STATIC" != "no"; then
    AC_MSG_CHECKING([for liblbug.a])
    LBUG_STATIC_LIB=""
    for dir in $LBUG_SEARCH_DIRS; do
      if test -r "$dir/liblbug.a"; then
        LBUG_STATIC_LIB="$dir/liblbug.a"
        break
      fi
      if test -r "$dir/lib/liblbug.a"; then
        LBUG_STATIC_LIB="$dir/lib/liblbug.a"
        break
      fi
    done

    if test -z "$LBUG_STATIC_LIB"; then
      AC_MSG_RESULT([not found])
      AC_MSG_ERROR([liblbug.a not found; download a liblbug-static release, or drop
--enable-ladybug-static to link dynamically.])
    fi
    AC_MSG_RESULT([$LBUG_STATIC_LIB])

    LDFLAGS="$LDFLAGS $LBUG_STATIC_LIB"

    dnl liblbug is C++; a static link has to pull in the C++ runtime explicitly.
    AC_MSG_CHECKING([which C++ runtime to link])
    case $host_os in
      darwin*)
        LDFLAGS="$LDFLAGS -lc++"
        AC_MSG_RESULT([libc++])
        ;;
      *)
        LDFLAGS="$LDFLAGS -lstdc++"
        AC_MSG_RESULT([libstdc++])

        dnl A static link re-exports every global symbol taken out of the archive. glibc binds
        dnl a STB_GNU_UNIQUE one, such as a locale facet id, process-wide no matter what
        dnl RTLD_DEEPBIND says — which would make this extension the first half of the crash
        dnl it exists to avoid. The liblbug 0.24.1 archive for Linux aarch64 has no
        dnl STB_GNU_UNIQUE symbol, but another build of liblbug can have such symbols.
        dnl ladybug.map keeps liblbug's own symbols visible (its downloaded extensions resolve
        dnl against them) and hides the rest; the file explains the split. --exclude-libs,ALL is
        dnl the blunter alternative and breaks `LOAD json`.
        dnl It is therefore not optional: a linker that refuses it stops configure.
        dnl
        dnl The first link has no script, so that a missing library is not reported as a
        dnl refused script. The probe defines get_module because LLD rejects a script that
        dnl names a missing symbol. Choose another linker with CC: the probe sees -fuse-ld in
        dnl LDFLAGS, but libtool drops it from the shared link of the extension.
        AC_MSG_CHECKING([whether liblbug.a and libstdc++ can be linked])
        AC_LINK_IFELSE([AC_LANG_PROGRAM([[]], [[]])],
          [AC_MSG_RESULT([yes])],
          [AC_MSG_RESULT([no])
           AC_MSG_ERROR([a test link with $LBUG_STATIC_LIB and -lstdc++ failed (see config.log).
Check the C compiler, LDFLAGS and that the libstdc++ development package is installed.])])

        AC_MSG_CHECKING([whether the linker accepts a version script])
        LADYBUG_VERSION_SCRIPT=`cd "$srcdir" && pwd`/ladybug.map
        LDFLAGS="$LDFLAGS -Wl,--version-script=$LADYBUG_VERSION_SCRIPT"
        AC_LINK_IFELSE([AC_LANG_PROGRAM([[void get_module(void) {}]], [[]])],
          [AC_MSG_RESULT([yes])],
          [AC_MSG_RESULT([no])
           AC_MSG_ERROR([the linker refused the version script $LADYBUG_VERSION_SCRIPT (see
config.log). --enable-ladybug-static needs it: without ladybug.map the extension re-exports
liblbug's bundled C++ runtime and can crash PHP. Use a linker that accepts
-Wl,--version-script, or drop --enable-ladybug-static to link dynamically.])])
        ;;
    esac
    AC_DEFINE([LADYBUG_STATIC_LIBLBUG], [1], [liblbug is linked statically])
  else
    AC_MSG_CHECKING([for the liblbug shared library])
    LBUG_LIB_DIR=""
    for dir in $LBUG_SEARCH_DIRS; do
      for candidate in "$dir/liblbug.dylib" "$dir/liblbug.so" "$dir/lib/liblbug.dylib" "$dir/lib/liblbug.so"; do
        if test -r "$candidate"; then
          LBUG_LIB_DIR=`dirname "$candidate"`
          break
        fi
      done
      if test -n "$LBUG_LIB_DIR"; then
        break
      fi
    done

    if test -z "$LBUG_LIB_DIR"; then
      AC_MSG_RESULT([not found])
      AC_MSG_ERROR([liblbug shared library not found. Pass --with-liblbug=DIR.])
    fi
    AC_MSG_RESULT([$LBUG_LIB_DIR])

    dnl Absolute, so that the extension finds liblbug without LD_LIBRARY_PATH.
    LBUG_LIB_DIR=`cd "$LBUG_LIB_DIR" && pwd`
    PHP_ADD_LIBRARY_WITH_PATH([lbug], [$LBUG_LIB_DIR], [LADYBUG_SHARED_LIBADD])
    LDFLAGS="$LDFLAGS -Wl,-rpath,$LBUG_LIB_DIR"
  fi

  PHP_SUBST([LADYBUG_SHARED_LIBADD])

  PHP_NEW_EXTENSION([ladybug],
    [ladybug.c ladybug_value.c],
    [$ext_shared],,
    [-Wall -Wextra -Wno-unused-parameter])
fi
