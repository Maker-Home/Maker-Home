# The door reader's tests on a computer: make -C tests
# The build goes to a folder outside the project, set by BUILD, so nothing lands here.

BUILD ?= /tmp/doorReaderTests
CXX ?= g++
CXXFLAGS = -std=c++11 -Wall -Wextra -O1 -g -fsanitize=address,undefined
SOURCES = hostTests.cpp ../doorReader/wiegand.cpp ../doorReader/answer.cpp \
          ../doorReader/decide.cpp ../doorReader/latch.cpp ../doorReader/http.cpp \
          ../doorReader/store.cpp

test: $(BUILD)/hostTests
	$(BUILD)/hostTests

$(BUILD)/hostTests: $(SOURCES) $(wildcard ../doorReader/*.h)
	mkdir -p $(BUILD)
	$(CXX) $(CXXFLAGS) -o $@ $(SOURCES)

.PHONY: test
